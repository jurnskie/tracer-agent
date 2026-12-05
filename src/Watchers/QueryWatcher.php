<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Tracer\Agent\Location;
use Tracer\Agent\Recorder;

class QueryWatcher implements Watcher
{
    public function __construct(
        private readonly Recorder $recorder,
        private readonly Location $location,
    ) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, $this->handle(...));
    }

    public function handle(QueryExecuted $event): void
    {
        if (in_array($event->connectionName, (array) config('tracer-agent.ignore_connections', []), true)) {
            return;
        }

        $this->recorder->record(
            'query',
            [
                'sql' => $event->sql,
                'connection' => $event->connectionName,
                'location' => $this->location->inTrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 25)),
            ],
            $event->time,
        );
    }
}
