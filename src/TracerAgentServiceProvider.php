<?php

namespace Tracer\Agent;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Events\Terminating;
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

        // The panel's settings for this environment, as the last ingest response gave them, before anything reads the config.
        $this->app->singleton(RemoteSettings::class, fn ($app) => new RemoteSettings($app['config'], $app->storagePath('framework/tracer-agent-settings.json')));
        $this->app->make(RemoteSettings::class)->applyStored();

        $this->app->singleton(Transport::class, fn ($app) => new HttpTransport(
            (string) $app['config']->get('tracer-agent.endpoint'),
            (string) $app['config']->get('tracer-agent.token'),
            (float) $app['config']->get('tracer-agent.timeout', 2),
            $app->make(RemoteSettings::class),
        ));

        $this->app->singleton(Recorder::class);
        $this->app->singleton(Lifecycle::class);
        $this->app->singleton(RequestWatcher::class);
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

        // A handled request is sent by the callback its Terminating listener adds last, so terminating callbacks
        // registered after the agent's are measured too.
        $this->app->terminating(function () {
            if (! $this->app->make(RequestWatcher::class)->awaitsTerminating()) {
                $this->app->make(Recorder::class)->flush();
            }
        });
    }

    /**
     * Mark the points of a request's lifecycle the phases are cut at. Bootstrap ends once every provider booted;
     * the controller starts in MarkController, appended last to the matched route's middleware, and ends when the
     * router starts preparing its response, which is rendered once that is done. Sending lasts until the kernel
     * starts terminating, and terminating until its last terminating callback, which sends the trace.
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
        $events->listen(Terminating::class, function () use ($lifecycle) {
            $lifecycle->terminating();

            $watcher = $this->app->make(RequestWatcher::class);
            if ($watcher->awaitsTerminating()) {
                // The kernel runs the terminating callbacks after this event, this one as the last of them.
                $this->app->terminating(function () use ($watcher) {
                    $watcher->terminated();
                    $this->app->make(Recorder::class)->flush();
                });
            }
        });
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
