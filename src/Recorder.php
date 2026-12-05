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

    /** Set while the current trace is the agent's own traffic: nothing is recorded until the next flush. */
    private bool $ignoring = false;

    public function __construct(private readonly Transport $transport) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $parentTraceId  the trace that queued this job, for a job run on a queue worker
     */
    public function record(string $type, array $payload, ?float $durationMs, ?DateTimeInterface $occurredAt = null, ?string $parentTraceId = null): void
    {
        if ($this->flushing || $this->ignoring) {
            return;
        }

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

        if (count($this->buffer) >= self::MAX_BUFFER) {
            $this->send($this->buffer);
            $this->buffer = [];
        }
    }

    /** Drop what the current trace recorded so far and record nothing more until the next flush. */
    public function ignoreTrace(): void
    {
        $this->buffer = [];
        $this->ignoring = true;
    }

    public function traceId(): string
    {
        return $this->traceId ??= (string) Str::ulid();
    }

    public function startTrace(): void
    {
        $this->traceId = null;
    }

    /** Send everything buffered, then forget it and the trace id, even when sending failed. */
    public function flush(): void
    {
        if ($this->flushing) {
            return;
        }

        $entries = $this->buffer;
        $this->buffer = [];
        $this->traceId = null;
        $this->ignoring = false;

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
