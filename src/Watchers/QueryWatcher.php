<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tracer\Agent\Location;
use Tracer\Agent\Recorder;

class QueryWatcher implements Watcher
{
    /** Below the dashboard's 20000 character limit, so one huge query never fails its whole batch. */
    private const MAX_SQL = 10_000;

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

        // QueryExecuted fires when the query is done: it started $event->time milliseconds ago.
        $this->recorder->record(
            'query',
            [
                'sql' => Str::limit($event->sql, self::MAX_SQL),
                'connection' => $event->connectionName,
                'location' => $this->location->inTrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 25)),
            ],
            $event->time,
            Carbon::createFromTimestamp(microtime(true) - $event->time / 1000, 'UTC'),
        );
    }
}
