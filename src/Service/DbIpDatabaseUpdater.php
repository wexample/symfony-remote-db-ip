<?php

namespace Wexample\SymfonyRemoteDbIp\Service;

use DateTimeImmutable;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\PhpRemote\Exception\RemoteException;
use Wexample\SymfonyRemote\Class\AbstractHttpRemote;

/**
 * DB-IP's monthly database, the one remote of this package: downloads the
 * month's file, or the previous month's while the new one is not out yet, and
 * puts it in place at once — a locator reading the old file never reads half
 * of the new one.
 *
 * A download that fails, or an answer that is not the archive, raises a
 * RemoteException; the file already on disk stays as it was.
 */
class DbIpDatabaseUpdater extends AbstractHttpRemote
{
    public const string KEY = 'db_ip';

    /** A month and a few days: the file is published monthly. */
    public const int MAX_AGE_DAYS = 32;

    /** The first bytes of a gzip file. */
    private const string GZIP_HEAD = "\x1f\x8b";

    /**
     * Seconds after which a file a download was writing is no longer being
     * written: a request gives up long before, after `timeout` seconds
     * without a byte.
     */
    private const int ABANDONED_AFTER = 3600;

    public function __construct(
        HttpClientInterface $httpClient,
        private readonly string $database,
        private readonly string $downloadUrl,
        ClientOptions $options = new ClientOptions(timeout: 60),
    ) {
        parent::__construct($httpClient, $options);
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'DB-IP, IP to Country Lite';
    }

    public function isStale(): bool
    {
        clearstatcache(true, $this->database);

        return ! is_file($this->database)
            || filemtime($this->database) < time() - self::MAX_AGE_DAYS * 86400;
    }

    /**
     * @return string the month of the file put in place, YYYY-MM
     *
     * @throws RemoteException  when neither month is published, the download fails, or it is not the archive
     * @throws RuntimeException when the file cannot be written
     */
    public function update(): string
    {
        foreach ($this->getMonths() as $month) {
            if ($this->fetch($month)) {
                return $month->format('Y-m');
            }
        }

        throw new RemoteException(self::KEY, 'No DB-IP database is published for this month or the previous one.');
    }

    protected function probe(): RemoteStatus
    {
        foreach ($this->getMonths() as $month) {
            $made = $this->request('HEAD', $this->getUrl($month), [], static fn (ResponseInterface $response): ?string => 404 === $response->getStatusCode()
                ? null
                : $response->getHeaders()['last-modified'][0] ?? 'at an unknown date');

            if (null !== $made) {
                return RemoteStatus::up(sprintf('%s published, made %s.', $month->format('Y-m'), $made));
            }
        }

        return RemoteStatus::down('Neither this month\'s database nor the previous one is published.');
    }

    /**
     * @return bool false while the month's file is not out (404): the previous month's is taken meanwhile
     */
    private function fetch(DateTimeImmutable $month): bool
    {
        $filesystem = new Filesystem();
        // A name of its own: two downloads at once — a scheduled one while the automatic one runs — each write
        // their file, and neither puts in place what the other is still writing.
        $temporary = $this->database.'.'.bin2hex(random_bytes(4)).'.part';
        $filesystem->mkdir(dirname($this->database));
        $this->removeAbandoned($filesystem);

        try {
            // Inflated to the file as it comes: the transport keeps no copy of the archive beside it.
            $published = $this->request('GET', $this->getUrl($month), ['buffer' => false], function (ResponseInterface $response) use ($temporary): bool {
                if (404 === $response->getStatusCode()) {
                    return false;
                }

                // Any other answer than the file raises here, before a byte is written.
                $response->getHeaders();
                $this->inflate($response, $temporary);

                return true;
            });

            if ($published) {
                $filesystem->rename($temporary, $this->database, true);
            }

            return $published;
        } finally {
            // What a failure left half-written; once renamed, nothing.
            $filesystem->remove($temporary);
        }
    }

    /**
     * What a download stopped before its end left behind — its process
     * killed, nothing removed its file —, once too old to be one still
     * running: each writing a file of its own, no later one overwrites it.
     */
    private function removeAbandoned(Filesystem $filesystem): void
    {
        $directory = dirname($this->database);
        $prefix = basename($this->database).'.';

        foreach (scandir($directory) ?: [] as $name) {
            $path = $directory.'/'.$name;

            if (str_starts_with($name, $prefix) && str_ends_with($name, '.part') && @filemtime($path) < time() - self::ABANDONED_AFTER) {
                $filesystem->remove($path);
            }
        }
    }

    /**
     * Inflated as it arrives, chunk by chunk, into $target: the archive is
     * some 20 MB and the database three times that, neither of which a
     * request's memory has to hold.
     */
    private function inflate(
        ResponseInterface $response,
        string $target
    ): void {
        $handle = fopen($target, 'wb');

        if (false === $handle) {
            throw new RuntimeException(sprintf('The file "%s" cannot be written.', $target));
        }

        try {
            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            $written = 0;
            $head = '';

            foreach ($this->httpClient->stream($response) as $chunk) {
                $data = $chunk->getContent();

                // Checked before inflating: a gateway's html page would
                // otherwise end as a warning out of zlib instead of a failure
                // the caller knows.
                if (strlen($head) < 2) {
                    $head .= substr($data, 0, 2 - strlen($head));

                    if (strlen($head) >= 2 && self::GZIP_HEAD !== $head) {
                        throw new RemoteException(self::KEY, 'The DB-IP download is not a gzip file.');
                    }
                }

                if ('' === $data) {
                    continue;
                }

                $inflated = inflate_add($inflate, $data, ZLIB_SYNC_FLUSH);

                if (false === $inflated) {
                    throw new RemoteException(self::KEY, 'The DB-IP download does not inflate.');
                }

                if (false === fwrite($handle, $inflated)) {
                    throw new RuntimeException(sprintf('The file "%s" cannot be written.', $target));
                }

                $written += strlen($inflated);
            }

            // Short of its end, the archive was cut on the way.
            if (ZLIB_STREAM_END !== inflate_get_status($inflate) || 0 === $written) {
                throw new RemoteException(self::KEY, 'The DB-IP download is not a whole gzip file.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return list<DateTimeImmutable> this month, then the previous one
     */
    private function getMonths(): array
    {
        $now = new DateTimeImmutable('first day of this month');

        return [$now, $now->modify('-1 month')];
    }

    private function getUrl(DateTimeImmutable $month): string
    {
        return sprintf($this->downloadUrl, $month->format('Y-m'));
    }
}
