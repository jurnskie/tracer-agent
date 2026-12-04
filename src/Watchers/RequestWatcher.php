<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Routing\Route;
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
        $path = '/'.ltrim($request->path(), '/');
        $status = $event->response->getStatusCode();
        $start = defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT');
        $start = is_numeric($start) ? (float) $start : null;

        $this->recorder->record(
            'request',
            [
                'method' => $request->method(),
                'uri' => $path,
                'route' => $this->route($request->route(), $path, $status),
                'status' => $status,
            ],
            $start === null ? null : (microtime(true) - $start) * 1000,
            $start === null ? null : Carbon::createFromTimestamp($start, 'UTC'),
        );
    }

    /**
     * The route the request is grouped by. A catch-all route, one parameter matching any path such as Statamic's
     * /{segments?}, serves every page of the site, so its pages are grouped by path instead. Not-found paths stay
     * on the route, so scanners probing random paths do not create a group each.
     */
    private function route(mixed $route, string $path, int $status): ?string
    {
        if (! $route instanceof Route) {
            return null;
        }

        $catchesAll = array_filter($route->wheres, fn ($pattern) => is_string($pattern) && str_ends_with($pattern, '.*')) !== [];

        return $catchesAll && $status !== 404 ? $path : '/'.ltrim($route->uri(), '/');
    }
}
