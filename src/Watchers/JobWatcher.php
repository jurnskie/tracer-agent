<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Queue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;
use Tracer\Agent\Recorder;

/**
 * A job on a queue worker is its own trace: it starts at JobProcessing and is sent
 * when the worker loops or stops, so the exception the worker reports after
 * JobFailed still lands in the job's trace. A sync job runs inside whatever
 * dispatched it and stays part of that trace.
 *
 * Every queued payload carries the trace that queued it, so a worker job is sent
 * with that trace as its parent_trace_id and the dashboard can link the two.
 *
 * A worker job also sends what it did: its queries, the jobs it queued and the peak
 * memory of its run. A sync job does not: those belong to the trace it runs in.
 *
 * A failed job carries the class and message of the exception that failed it, so the
 * dashboard can say why even when the caller caught the exception and nothing reported it.
 */
class JobWatcher implements Watcher
{
    /** The key under which a queued job's payload carries the trace that queued it. */
    public const PAYLOAD_KEY = 'tracer';

    /** Below the dashboard's 10000 character limit. */
    private const MAX_MESSAGE = 5000;

    /** @var array<int, array{at: float, parent: ?string, worker: bool}> */
    private array $started = [];

    public function __construct(private readonly Recorder $recorder) {}

    public function register(Dispatcher $events): void
    {
        Queue::createPayloadUsing(function (?string $connection) {
            if ($connection !== 'sync') {
                $this->recorder->countQueuedJob();
            }

            return [self::PAYLOAD_KEY => ['parent_trace_id' => $this->recorder->traceId()]];
        });

        $events->listen(JobProcessing::class, $this->processing(...));
        $events->listen(JobProcessed::class, fn (JobProcessed $event) => $this->finish($event->job, $event->connectionName, $event->job->isReleased() ? 'released' : 'processed'));
        $events->listen(JobFailed::class, fn (JobFailed $event) => $this->finish($event->job, $event->connectionName, 'failed', $event->exception));
        $events->listen(JobReleasedAfterException::class, fn (JobReleasedAfterException $event) => $this->finish($event->job, $event->connectionName, 'released'));
        $events->listen(Looping::class, fn () => $this->recorder->flush());
        $events->listen(WorkerStopping::class, fn () => $this->recorder->flush());
    }

    public function processing(JobProcessing $event): void
    {
        $parent = null;
        $worker = $this->onWorker($event->job, $event->connectionName);

        if ($worker) {
            $this->recorder->flush();
            $this->recorder->startTrace();
            $parent = $this->parentTraceId($event->job);
            memory_reset_peak_usage();
        }

        $this->started[spl_object_id($event->job)] = ['at' => microtime(true), 'parent' => $parent, 'worker' => $worker];
    }

    /** A sync connection may have any name, so the job class tells too. */
    private function onWorker(Job $job, string $connection): bool
    {
        return $connection !== 'sync' && ! $job instanceof SyncJob;
    }

    private function finish(Job $job, string $connection, string $status, ?Throwable $exception = null): void
    {
        $started = $this->started[spl_object_id($job)] ?? null;
        unset($this->started[spl_object_id($job)]);

        $this->recorder->record(
            'job',
            [
                'name' => $job->resolveName(),
                'queue' => $job->getQueue() ?: 'default',
                'connection' => $connection,
                'status' => $status,
                'attempt' => max(1, $job->attempts()),
                ...(($started['worker'] ?? false) ? [...$this->recorder->counts(), 'memory' => memory_get_peak_usage(true)] : []),
                ...($exception === null ? [] : ['error' => [
                    'class' => $exception::class,
                    'message' => Str::limit($exception->getMessage(), self::MAX_MESSAGE),
                ]]),
            ],
            $started === null ? null : (microtime(true) - $started['at']) * 1000,
            $started === null ? null : Carbon::createFromTimestamp($started['at'], 'UTC'),
            $started['parent'] ?? null,
        );
    }

    /** Read when the job starts: some drivers (beanstalkd) cannot read a job's payload once it was processed. */
    private function parentTraceId(Job $job): ?string
    {
        $parent = $job->payload()[self::PAYLOAD_KEY]['parent_trace_id'] ?? null;

        return is_string($parent) && $parent !== '' ? $parent : null;
    }
}
