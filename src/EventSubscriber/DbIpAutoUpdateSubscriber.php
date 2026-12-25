<?php

namespace Wexample\SymfonyRemoteDbIp\EventSubscriber;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Wexample\PhpRemote\Class\RemoteGuard;
use Wexample\SymfonyRemoteDbIp\Service\DbIpDatabaseUpdater;

/**
 * Keeps the database of the month without a scheduler: after a response has
 * left, the file is downloaded again when missing or a month old. The
 * download is marked before it starts, so two workers do not both fetch it;
 * a failure keeps the mark and waits for the next day, reported as the
 * remote's (`call_failed`): logged, and an incident where the app follows
 * them.
 *
 * Whether there is something to download is asked of the file, not of the
 * mark: the cache may be shared by machines that each keep a file of their
 * own, and may outlive a file a release started without.
 */
class DbIpAutoUpdateSubscriber implements EventSubscriberInterface
{
    private const string CACHE_KEY = 'wexample_symfony_remote_db_ip.checked';

    public function __construct(
        private readonly DbIpDatabaseUpdater $updater,
        private readonly CacheItemPoolInterface $cache,
        private readonly RemoteGuard $guard,
        private readonly bool $autoUpdate,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => ['onTerminate', -1024]];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if (! $this->autoUpdate || ! $event->isMainRequest()) {
            return;
        }

        if (! $this->updater->isStale()) {
            return;
        }

        $checked = $this->cache->getItem(self::CACHE_KEY);

        if ($checked->isHit()) {
            return;
        }

        $this->cache->save($checked->set(true)->expiresAfter(86400));
        $this->guard->attempt($this->updater, $this->updater->update(...));

        // A file in place says by itself that nothing is left to do: kept, the mark would hold back the next
        // machine without one, and this one the day its file is gone.
        if (! $this->updater->isStale()) {
            $this->cache->deleteItem(self::CACHE_KEY);
        }
    }
}
