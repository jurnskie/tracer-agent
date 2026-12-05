<?php

namespace Tracer\Agent;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Recorder
{
    public const BATCH_SIZE = 500;

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private ?string $traceId = null;

    private bool $flushing = false;

    public function __construct(private readonly Transport $transport) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  string|null  $parentTraceId  the trace that queued this job, for a job run on a queue worker
     */
    public function record(string $type, array $payload, ?float $durationMs, ?DateTimeInterface $occurredAt = null, ?string $parentTraceId = null): void
    {
        if ($this->flushing) {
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

        $this->flushing = true;

        try {
            foreach (array_chunk($entries, self::BATCH_SIZE) as $chunk) {
                $this->transport->send($chunk);
            }
        } finally {
            $this->flushing = false;
        }
    }
}
