<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Tracer\Agent\Recorder;

class QueryWatcher implements Watcher
{
    public function __construct(private readonly Recorder $recorder) {}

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
                'location' => $this->location(),
            ],
            $event->time,
        );
    }

    /** The first application frame that triggered the query, as path:line relative to base_path. */
    private function location(): ?string
    {
        $own = dirname(__DIR__).DIRECTORY_SEPARATOR;
        $vendor = DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 50) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file === null || str_contains($file, $vendor) || str_starts_with($file, $own)) {
                continue;
            }

            $base = base_path().DIRECTORY_SEPARATOR;

            return (str_starts_with($file, $base) ? substr($file, strlen($base)) : $file).':'.($frame['line'] ?? 0);
        }

        return null;
    }
}
