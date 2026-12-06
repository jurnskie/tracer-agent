<?php

namespace Tracer\Agent;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\PreparingResponse;
use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Events\Routing;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use Tracer\Agent\Http\MarkController;
use Tracer\Agent\Watchers\CacheWatcher;
use Tracer\Agent\Watchers\ExceptionWatcher;
use Tracer\Agent\Watchers\JobWatcher;
use Tracer\Agent\Watchers\OutgoingRequestWatcher;
use Tracer\Agent\Watchers\QueryWatcher;
use Tracer\Agent\Watchers\RequestWatcher;
use Tracer\Agent\Watchers\Watcher;

class TracerAgentServiceProvider extends ServiceProvider
{
    /** @var list<class-string<Watcher>> */
    private const WATCHERS = [
        RequestWatcher::class,
        ExceptionWatcher::class,
        QueryWatcher::class,
        JobWatcher::class,
        OutgoingRequestWatcher::class,
        CacheWatcher::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tracer-agent.php', 'tracer-agent');

        $this->app->singleton(Transport::class, fn ($app) => new HttpTransport(
            (string) $app['config']->get('tracer-agent.endpoint'),
            (string) $app['config']->get('tracer-agent.token'),
            (float) $app['config']->get('tracer-agent.timeout', 2),
        ));

        $this->app->singleton(Recorder::class);
        $this->app->singleton(Lifecycle::class);
        $this->app->singleton(Location::class, fn ($app) => new Location(
            $app->basePath(),
            $app->publicPath(),
            dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2),
        ));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/tracer-agent.php' => config_path('tracer-agent.php'),
        ], 'tracer-agent-config');

        if (! $this->isActive()) {
            return;
        }

        $events = $this->app->make(Dispatcher::class);

        $this->watchLifecycle($events);

        foreach (self::WATCHERS as $watcher) {
            if ($watcher === CacheWatcher::class && ! config('tracer-agent.capture_cache', true)) {
                continue;
            }
            $this->app->make($watcher)->register($events);
        }

        // Routing starts before any controller or route middleware runs, also per request under Octane.
        $events->listen(Routing::class, function (Routing $event) {
            if ($this->isOwnTraffic($event->request)) {
                $this->app->make(Recorder::class)->ignoreTrace();
            }
        });

        $this->app->terminating(fn () => $this->app->make(Recorder::class)->flush());
    }

    /**
     * Mark the points of a request's lifecycle the phases are cut at. Bootstrap ends once every provider booted;
     * the controller starts in MarkController, appended last to the matched route's middleware, and ends when the
     * router starts preparing its response, which is rendered once that is done.
     */
    private function watchLifecycle(Dispatcher $events): void
    {
        $lifecycle = $this->app->make(Lifecycle::class);

        $this->app->booted(fn () => $lifecycle->booted());

        $events->listen(Routing::class, fn () => $lifecycle->reset());
        $events->listen(RouteMatched::class, function (RouteMatched $event) {
            // Routes outlive the request under Octane and in the route cache: add the marker once.
            $middleware = $event->route->gatherMiddleware();
            if (! in_array(MarkController::class, $middleware, true)) {
                $event->route->computedMiddleware = [...$middleware, MarkController::class];
            }
        });
        $events->listen(PreparingResponse::class, fn () => $lifecycle->preparingResponse());
        $events->listen(ResponsePrepared::class, fn () => $lifecycle->responsePrepared());
    }

    /**
     * An ingest request sent by an agent, or one to this app's own configured ingest path: recording it
     * would send a batch about the batch, forever.
     */
    private function isOwnTraffic(Request $request): bool
    {
        if ($request->hasHeader(HttpTransport::HEADER)) {
            return true;
        }

        $path = parse_url((string) config('tracer-agent.endpoint'), PHP_URL_PATH);

        return is_string($path) && trim($path, '/') !== '' && trim($path, '/') === trim($request->path(), '/');
    }

    private function isActive(): bool
    {
        return (bool) config('tracer-agent.enabled') && filled(config('tracer-agent.token'));
    }
}
