<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Cache\Events\CacheEvent;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyForgetFailed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWriteFailed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tracer\Agent\Location;
use Tracer\Agent\Recorder;

/**
 * Cache reads, writes and forgets, timed from the event before to the event after. Every operation is counted for
 * the trace; only the ones worth a row are recorded: misses, writes and forgets, and hits that took at least
 * SLOW_HIT_MS. A page that reads hundreds of keys (Statamic's Stache does) so sends its counts, not hundreds of rows.
 * A forget that found no key is not recorded: Laravel reports it as failed, and Statamic forgets every asset's key
 * on each page, so it would fill the trace with failures that are none.
 */
class CacheWatcher implements Watcher
{
    /** Hits faster than this are counted but not recorded. */
    public const SLOW_HIT_MS = 1.0;

    /** The most cache entries recorded per trace; the counts keep going. */
    public const MAX_ENTRIES = 200;

    /** Below the dashboard's 1024 character limit. */
    private const MAX_KEY = 500;

    /** Operations whose end event never came are dropped beyond this many. */
    private const MAX_IN_FLIGHT = 1000;

    /** @var array<string, list<float>> start times by operation, store and key, oldest first */
    private array $started = [];

    public function __construct(
        private readonly Recorder $recorder,
        private readonly Location $location,
    ) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(RetrievingKey::class, function (RetrievingKey $event) {
            $this->start('get', $event->storeName, $event->key);
        });
        $events->listen(RetrievingManyKeys::class, function (RetrievingManyKeys $event) {
            foreach ($event->keys as $key) {
                $this->start('get', $event->storeName, $key);
            }
        });
        $events->listen(CacheHit::class, fn (CacheHit $event) => $this->finish('get', $event, 'hit'));
        $events->listen(CacheMissed::class, fn (CacheMissed $event) => $this->finish('get', $event, 'miss'));

        $events->listen(WritingKey::class, function (WritingKey $event) {
            $this->start('write', $event->storeName, $event->key);
        });
        $events->listen(WritingManyKeys::class, function (WritingManyKeys $event) {
            foreach ($event->keys as $key) {
                $this->start('write', $event->storeName, $key);
            }
        });
        $events->listen(KeyWritten::class, fn (KeyWritten $event) => $this->finish('write', $event, 'write'));
        $events->listen(KeyWriteFailed::class, fn (KeyWriteFailed $event) => $this->finish('write', $event, 'write_failed'));

        $events->listen(ForgettingKey::class, function (ForgettingKey $event) {
            $this->start('forget', $event->storeName, $event->key);
        });
        $events->listen(KeyForgotten::class, fn (KeyForgotten $event) => $this->finish('forget', $event, 'forget'));
        $events->listen(KeyForgetFailed::class, fn (KeyForgetFailed $event) => $this->finish('forget', $event, 'forget_failed'));
    }

    private function start(string $operation, ?string $store, mixed $key): void
    {
        if (count($this->started) >= self::MAX_IN_FLIGHT) {
            $this->started = [];
        }
        $this->started[$this->key($operation, $store, $key)][] = microtime(true);
    }

    private function finish(string $operation, CacheEvent $event, string $result): void
    {
        $key = $this->key($operation, $event->storeName, $event->key);
        $startedAt = isset($this->started[$key]) ? array_shift($this->started[$key]) : null;
        if (($this->started[$key] ?? []) === []) {
            unset($this->started[$key]);
        }

        $durationMs = $startedAt === null ? null : (microtime(true) - $startedAt) * 1000;
        $this->recorder->countCache($result, $durationMs ?? 0.0);

        if ($result === 'forget_failed' || ($result === 'hit' && ($durationMs ?? 0.0) < self::SLOW_HIT_MS)) {
            return;
        }
        if ($this->recorder->recordedInTrace('cache') >= self::MAX_ENTRIES) {
            return;
        }

        $this->recorder->record(
            'cache',
            [
                'store' => $event->storeName ?? 'default',
                'key' => Str::limit($event->key, self::MAX_KEY, ''),
                'operation' => $result,
                'location' => $this->location->inTrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40)),
            ],
            $durationMs,
            $startedAt === null ? null : Carbon::createFromTimestamp($startedAt, 'UTC'),
        );
    }

    private function key(string $operation, ?string $store, mixed $key): string
    {
        return $operation.'|'.$store.'|'.$key;
    }
}
