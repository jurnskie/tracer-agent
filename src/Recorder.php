<?php

namespace Tracer\Agent;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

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

    public function __construct(private readonly Transport $transport) {}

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
    }

    /** Send everything buffered, then forget it and the trace id, even when sending failed. */
    public function flush(): void
    {
        if ($this->flushing) {
            return;
        }

        $entries = $this->buffer;
        $this->buffer = [];
        $this->generation++;
        $this->traceId = null;
        $this->ignoring = false;
        $this->counts = self::NO_COUNTS;
        $this->recorded = [];

        $this->send($entries);
    }

    /**
     * Send in batches, keeping the trace id: the request entry comes last, and the dashboard links the
     * queries of earlier batches to it when it arrives. Stops at the first batch that cannot reach the
     * dashboard, so an outage costs one timeout, not one per batch.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    private function send(array $entries): void
    {
        $this->flushing = true;

        try {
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
