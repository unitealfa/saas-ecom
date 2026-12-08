<?php

namespace App\Services\Central\Console;

use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;

final class OwnedScheduleMutex extends CacheEventMutex
{
    /** @var array<string, Lock> */
    private array $held = [];

    public function create(Event $event): bool
    {
        $name = $event->mutexName();
        $store = $this->cache->store($this->store)->getStore();

        if (! $store instanceof LockProvider) {
            throw new \LogicException('Scheduler cache store must support locks.');
        }

        $lock = $store->lock($name, $event->expiresAt * 60);
        if (! $lock->get()) {
            return false;
        }
        $this->held[$name] = $lock;

        return true;
    }

    public function forget(Event $event): void
    {
        $name = $event->mutexName();
        $lock = $this->held[$name] ?? null;
        unset($this->held[$name]);
        $lock?->release();
    }
}
