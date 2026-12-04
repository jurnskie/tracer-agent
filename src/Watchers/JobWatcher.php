<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Tracer\Agent\Recorder;

class JobWatcher implements Watcher
{
    /** @var array<int, float> */
    private array $started = [];

    public function __construct(private readonly Recorder $recorder) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(JobProcessing::class, $this->processing(...));
        $events->listen(JobProcessed::class, fn (JobProcessed $event) => $this->finish($event->job, $event->connectionName, 'processed'));
        $events->listen(JobFailed::class, fn (JobFailed $event) => $this->finish($event->job, $event->connectionName, 'failed'));
        $events->listen(JobReleasedAfterException::class, fn (JobReleasedAfterException $event) => $this->finish($event->job, $event->connectionName, 'released'));
    }

    public function processing(JobProcessing $event): void
    {
        $this->recorder->flush();
        $this->recorder->startTrace();

        $this->started[spl_object_id($event->job)] = microtime(true);
    }

    private function finish(Job $job, string $connection, string $status): void
    {
        $start = $this->started[spl_object_id($job)] ?? null;
        unset($this->started[spl_object_id($job)]);

        $this->recorder->record(
            'job',
            [
                'name' => $job->resolveName(),
                'queue' => $job->getQueue() ?: 'default',
                'connection' => $connection,
                'status' => $status,
                'attempt' => max(1, $job->attempts()),
            ],
            $start === null ? null : (microtime(true) - $start) * 1000,
        );

        $this->recorder->flush();
    }
}
