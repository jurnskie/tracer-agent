<?php

namespace Tracer\Agent;

use Closure;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Buffers what the current trace records and sends it when the trace ends.
 *
 * Sampling is decided then, on the whole trace, not when it starts: a trace with an exception, a server error, a
 * failed job or a request or job slower than keep_slower_than_ms is always sent, and so is one that already went
 * out in part (a long command). Any other trace is kept one time in N, its entries sent with weight N so the
 * dashboard counts each N times and its totals stay right.
 */
class Recorder
{
    public const BATCH_SIZE = 500;

    /** A long command or worker run sends what it has once this many entries wait, instead of growing without end. */
    public const MAX_BUFFER = 5000;

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private ?string $traceId = null;

    private bool $flushing = false;

    /** Bumped whenever the buffer is emptied, so a key from record() never points at a later entry. */
    private int $generation = 0;

    /** Set while the current trace is the agent's own traffic: nothing is recorded until the next flush. */
    private bool $ignoring = false;

    /**
     * What the current trace did, counted apart from the buffer so a sent or dropped entry still counts.
     *
     * @var array{queries: int, jobs_queued: int, cache: array{hits: int, misses: int, writes: int, ms: float}}
     */
    private array $counts = self::NO_COUNTS;

    private const NO_COUNTS = ['queries' => 0, 'jobs_queued' => 0, 'cache' => ['hits' => 0, 'misses' => 0, 'writes' => 0, 'ms' => 0.0]];

    /** @var array<string, int> entries recorded in the current trace, per type */
    private array $recorded = [];

    /** The current trace's own rate (Http\\Sample on its route), instead of the configured ones. */
    private ?int $traceEvery = null;

    /** Whether part of the current trace was already sent, so it has to be kept whole. */
    private bool $sentEarly = false;

    /** @var Closure(int): bool whether a trace that is kept one time in N is kept this time */
    private Closure $lottery;

    public function __construct(private readonly Transport $transport)
    {
        $this->lottery = fn (int $every) => random_int(1, $every) === 1;
    }

    /** The sample rate for the current trace only, as Http\Sample sets it for a route. */
    public function sampleTrace(float $rate): void
    {
        $this->traceEvery = $this->every($rate);
    }

    /** @param  Closure(int): bool  $lottery  decides whether a trace kept one time in N is kept, for tests */
    public function useLottery(Closure $lottery): void
    {
        $this->lottery = $lottery;
    }

    /** A rate as "one in N": 1 for 1 or more, 0 for 0 or less, otherwise 1 / rate rounded, at most 1000. */
    private function every(float $rate): int
    {
        if ($rate >= 1) {
            return 1;
        }

        return $rate <= 0 ? 0 : min((int) round(1 / $rate), 1000);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $parentTraceId  the trace that queued this job, for a job run on a queue worker
     * @return string|null a key for amend() while the entry waits in the buffer, null when nothing was recorded
     */
    public function record(string $type, array $payload, ?float $durationMs, ?DateTimeInterface $occurredAt = null, ?string $parentTraceId = null): ?string
    {
        if ($this->flushing || $this->ignoring) {
            return null;
        }

        if ($type === 'query') {
            $this->counts['queries']++;
        }
        $this->recorded[$type] = ($this->recorded[$type] ?? 0) + 1;

        $entry = [
            'type' => $type,
            'trace_id' => $this->traceId(),
            'occurred_at' => Carbon::instance($occurredAt ?? Carbon::now())->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'duration_ms' => $durationMs === null ? null : round($durationMs, 3),
            'payload' => $payload,
        ];

        if ($parentTraceId !== null) {
            $entry['parent_trace_id'] = $parentTraceId;
        }

        $this->buffer[] = $entry;
        $key = $this->generation.':'.(count($this->buffer) - 1);

        if (count($this->buffer) >= self::MAX_BUFFER) {
            $this->send($this->buffer);
            $this->buffer = [];
            $this->generation++;
            $this->sentEarly = true;
        }

        return $key;
    }

    /**
     * Change payload keys of an entry that is still buffered, for what is only known after it was recorded.
     * An entry that was already sent stays as it went out.
     *
     * @param  array<string, mixed>  $payload
     */
    public function amend(string $key, array $payload): void
    {
        [$generation, $index] = array_map('intval', explode(':', $key, 2));

        if ($generation === $this->generation && isset($this->buffer[$index])) {
            $this->buffer[$index]['payload'] = [...$this->buffer[$index]['payload'], ...$payload];
        }
    }

    /** Count a job the current trace pushed onto a queue. */
    public function countQueuedJob(): void
    {
        if (! $this->flushing && ! $this->ignoring) {
            $this->counts['jobs_queued']++;
        }
    }

    /** Count a cache operation of the current trace: hit, miss, write or forget, and how long it took. */
    public function countCache(string $result, float $durationMs): void
    {
        if ($this->flushing || $this->ignoring) {
            return;
        }

        $bucket = match ($result) {
            'hit' => 'hits',
            'miss' => 'misses',
            'write', 'write_failed' => 'writes',
            default => null,
        };
        if ($bucket !== null) {
            $this->counts['cache'][$bucket]++;
        }
        $this->counts['cache']['ms'] = round($this->counts['cache']['ms'] + $durationMs, 3);
    }

    /** How many entries of a type the current trace recorded so far, sent or still buffered. */
    public function recordedInTrace(string $type): int
    {
        return $this->recorded[$type] ?? 0;
    }

    /**
     * The queries recorded, the jobs queued and the cache operations of the current trace so far.
     *
     * @return array{queries: int, jobs_queued: int, cache: array{hits: int, misses: int, writes: int, ms: float}}
     */
    public function counts(): array
    {
        return $this->counts;
    }

    /** Drop what the current trace recorded so far and record nothing more until the next flush. */
    public function ignoreTrace(): void
    {
        $this->buffer = [];
        $this->generation++;
        $this->ignoring = true;
    }

    public function traceId(): string
    {
        return $this->traceId ??= (string) Str::ulid();
    }

    public function startTrace(): void
    {
        $this->traceId = null;
        $this->counts = self::NO_COUNTS;
        $this->recorded = [];
        $this->traceEvery = null;
        $this->sentEarly = false;
    }

    /** Send everything buffered, then forget it and the trace id, even when sending failed. */
    public function flush(): void
    {
        if ($this->flushing) {
            return;
        }

        $entries = $this->sampled($this->buffer, $this->traceEvery ?? $this->configuredEvery($this->buffer), $this->sentEarly);
        $dropped = $entries === [] && $this->buffer !== [];
        $this->buffer = [];
        $this->generation++;
        $this->traceId = null;
        $this->ignoring = false;
        $this->counts = self::NO_COUNTS;
        $this->recorded = [];
        $this->traceEvery = null;
        $this->sentEarly = false;

        $this->send($entries, checkSettings: $dropped);
    }

    /**
     * The trace's entries as they should go out: all of them when it is always kept, none when the lottery drops it,
     * or all with weight N when it is kept one time in N.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function sampled(array $entries, int $every, bool $sentEarly): array
    {
        if ($every === 1 || $entries === [] || $sentEarly || $this->alwaysKept($entries)) {
            return $entries;
        }
        if ($every === 0 || ! ($this->lottery)($every)) {
            return [];
        }

        return array_map(fn (array $entry) => [...$entry, 'weight' => $every], $entries);
    }

    /**
     * The rate tracer-agent config sets for this trace: its route's own in sample_routes ("GET /cart/{id}", as the
     * dashboard names a route), or else sample_rate. Read when the trace is sent, so settings from the panel that
     * arrived meanwhile count.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function configuredEvery(array $entries): int
    {
        $routes = (array) config('tracer-agent.sample_routes', []);
        foreach ($routes === [] ? [] : $entries as $entry) {
            if ($entry['type'] === 'request') {
                $name = $entry['payload']['method'].' '.($entry['payload']['route'] ?? $entry['payload']['uri']);
                if (isset($routes[$name]) && is_numeric($routes[$name])) {
                    return $this->every((float) $routes[$name]);
                }
            }
        }

        return $this->every((float) config('tracer-agent.sample_rate', 1.0));
    }

    /** @param  list<array<string, mixed>>  $entries */
    private function alwaysKept(array $entries): bool
    {
        foreach ($entries as $entry) {
            $failed = match ($entry['type']) {
                'exception' => true,
                'request' => (int) ($entry['payload']['status'] ?? 0) >= 500,
                'job' => ($entry['payload']['status'] ?? null) === 'failed',
                default => false,
            };
            $slow = in_array($entry['type'], ['request', 'job'], true) && ($entry['duration_ms'] ?? 0) >= (float) config('tracer-agent.keep_slower_than_ms', 1000);

            if ($failed || $slow) {
                return true;
            }
        }

        return false;
    }

    /**
     * Send in batches, keeping the trace id: the request entry comes last, and the dashboard links the
     * queries of earlier batches to it when it arrives. Stops at the first batch that cannot reach the
     * dashboard, so an outage costs one timeout, not one per batch.
     *
     * A trace the lottery dropped brings no ingest response, so no new settings: the transport asks for them instead,
     * as often as it allows (at most once a minute), so a sample rate turned back up still arrives soon.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function send(array $entries, bool $checkSettings = false): void
    {
        $this->flushing = true;

        try {
            if ($checkSettings && $this->transport instanceof ChecksSettings) {
                $this->transport->checkSettings();
            }
            foreach (array_chunk($entries, self::BATCH_SIZE) as $chunk) {
                if (! $this->transport->send($chunk)) {
                    return;
                }
            }
        } finally {
            $this->flushing = false;
        }
    }
}
