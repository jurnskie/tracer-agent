<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tracer\Agent\Lifecycle;
use Tracer\Agent\Recorder;

class RequestWatcher implements Watcher
{
    /** The route of a 404 that matched no route at all: one group for every path a scanner probes. */
    public const NOT_FOUND_ROUTE = '<404>';

    /** Below the dashboard's 2048 character limit. */
    private const MAX_URI = 2000;

    /** Route parameters whose values are secrets, matched as part of the name: token, reset_token, … */
    private const SENSITIVE = ['token', 'hash', 'signature', 'secret', 'password'];

    /** Below the dashboard's 512 character limit. */
    private const MAX_ACTION = 500;

    private const OCTANE_REQUEST_RECEIVED = 'Laravel\Octane\Events\RequestReceived';

    /** When Octane handed the current request to the worker. */
    private ?float $receivedAt = null;

    /**
     * The handled request whose sending and terminating are still to be measured: its entry's key, its start, when
     * it was handled and the phases sent so far.
     *
     * @var array{key: string, start: float, handled: float, phases: list<array<string, mixed>>}|null
     */
    private ?array $pending = null;

    public function __construct(private readonly Recorder $recorder, private readonly Lifecycle $lifecycle) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(RequestHandled::class, $this->handle(...));

        if (class_exists(self::OCTANE_REQUEST_RECEIVED)) {
            $events->listen(self::OCTANE_REQUEST_RECEIVED, function () {
                $this->receivedAt = microtime(true);
                // The worker's peak so far belongs to earlier requests.
                memory_reset_peak_usage();
            });
        }
    }

    public function handle(RequestHandled $event): void
    {
        $request = $event->request;
        $route = $request->route();
        $path = $this->maskedPath($request, $route instanceof Route ? $route : null);
        $status = $event->response->getStatusCode();
        $start = $this->start($request);
        $end = microtime(true);
        $this->receivedAt = null;
        $phases = $start === null ? null : $this->lifecycle->phases($start, $end);

        $key = $this->recorder->record(
            'request',
            [
                'method' => $request->method(),
                'uri' => Str::limit($path, self::MAX_URI, ''),
                'route' => $this->route($route, $path, $status),
                'action' => $route instanceof Route ? Str::limit($route->getActionName(), self::MAX_ACTION, '') : null,
                'status' => $status,
                ...$this->recorder->counts(),
                'memory' => memory_get_peak_usage(true),
                'phases' => $phases,
            ],
            $start === null ? null : ($end - $start) * 1000,
            $start === null ? null : Carbon::createFromTimestamp($start, 'UTC'),
        );

        $this->pending = $key === null || $start === null || $phases === null
            ? null
            : ['key' => $key, 'start' => $start, 'handled' => $end, 'phases' => $phases];
    }

    /** Whether a handled request still waits for its sending and terminating to be measured. */
    public function awaitsTerminating(): bool
    {
        return $this->pending !== null;
    }

    /**
     * Called while the kernel terminates, right before the trace is sent: adds sending the response and
     * terminating to the handled request's phases. Its duration stays the time until the response was handled.
     */
    public function terminated(?float $at = null): void
    {
        if ($this->pending === null) {
            return;
        }

        ['key' => $key, 'start' => $start, 'handled' => $handled, 'phases' => $phases] = $this->pending;
        $this->pending = null;

        $after = $this->lifecycle->afterResponse($start, $handled, $at ?? microtime(true));
        if ($after !== []) {
            $this->recorder->amend($key, ['phases' => [...$phases, ...$after]]);
        }
    }

    /**
     * When the request started. LARAVEL_START is set once per process, so in a long-lived worker (Octane,
     * FrankenPHP) it is hours old: the newer of it and REQUEST_TIME_FLOAT is this request's start.
     */
    private function start(Request $request): ?float
    {
        if ($this->receivedAt !== null) {
            return $this->receivedAt;
        }

        $candidates = array_filter(
            [defined('LARAVEL_START') ? LARAVEL_START : null, $request->server('REQUEST_TIME_FLOAT')],
            fn ($value) => is_numeric($value),
        );

        return $candidates === [] ? null : (float) max($candidates);
    }

    /** The path with the values of secret route parameters replaced by {name}. */
    private function maskedPath(Request $request, ?Route $route): string
    {
        $segments = explode('/', ltrim($request->path(), '/'));

        foreach ($route?->parameters() ?? [] as $name => $value) {
            if (! is_string($value) || $value === '' || ! Str::contains(strtolower((string) $name), self::SENSITIVE)) {
                continue;
            }

            foreach ($segments as $index => $segment) {
                if (rawurldecode($segment) === $value) {
                    $segments[$index] = '{'.$name.'}';
                }
            }
        }

        return '/'.implode('/', $segments);
    }

    /**
     * The route the request is grouped by. A catch-all route, a single parameter matching any path such as
     * Statamic's /{segments?}, serves every page of the site, so its pages are grouped by path instead. A route
     * with a fixed prefix before such a parameter, such as Glide's /img/{path}, serves one kind of thing (images)
     * and stays one group. Not-found paths stay on the route, and a 404 that matched no route at all goes to
     * NOT_FOUND_ROUTE, so scanners probing random paths do not create a group each.
     */
    private function route(mixed $route, string $path, int $status): ?string
    {
        if (! $route instanceof Route) {
            return $status === 404 ? self::NOT_FOUND_ROUTE : null;
        }

        $catchesAll = preg_match('/^\{(\w+)\??\}$/', trim($route->uri(), '/'), $parameter) === 1
            && str_ends_with((string) ($route->wheres[$parameter[1]] ?? ''), '.*');

        return $catchesAll && $status !== 404 ? Str::limit($path, self::MAX_URI, '') : '/'.ltrim($route->uri(), '/');
    }
}
