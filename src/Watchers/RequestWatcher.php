<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Carbon;
use Tracer\Agent\Recorder;

class RequestWatcher implements Watcher
{
    public function __construct(private readonly Recorder $recorder) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(RequestHandled::class, $this->handle(...));
    }

    public function handle(RequestHandled $event): void
    {
        $request = $event->request;
        $route = $request->route()?->uri();
        $start = defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT');
        $start = is_numeric($start) ? (float) $start : null;

        $this->recorder->record(
            'request',
            [
                'method' => $request->method(),
                'uri' => '/'.ltrim($request->path(), '/'),
                'route' => $route === null ? null : '/'.ltrim($route, '/'),
                'status' => $event->response->getStatusCode(),
            ],
            $start === null ? null : (microtime(true) - $start) * 1000,
            $start === null ? null : Carbon::createFromTimestamp($start, 'UTC'),
        );
    }
}
