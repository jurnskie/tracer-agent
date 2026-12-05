<?php

namespace Tracer\Agent\Tests\Support;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;

/** A job as a queue worker sees it, without a queue behind it. */
class WorkerJob extends Job implements JobContract
{
    public function __construct(Container $container, private readonly string $body, string $connectionName, string $queue)
    {
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
    }

    public function getJobId()
    {
        return 'worker-job';
    }

    public function getRawBody()
    {
        return $this->body;
    }

    public function attempts()
    {
        return 1;
    }
}
