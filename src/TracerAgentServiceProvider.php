<?php

namespace Tracer\Agent;

use Composer\Autoload\ClassLoader;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use Tracer\Agent\Watchers\ExceptionWatcher;
use Tracer\Agent\Watchers\JobWatcher;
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

        foreach (self::WATCHERS as $watcher) {
            $this->app->make($watcher)->register($events);
        }

        $this->app->terminating(fn () => $this->app->make(Recorder::class)->flush());
    }

    private function isActive(): bool
    {
        return (bool) config('tracer-agent.enabled') && filled(config('tracer-agent.token'));
    }
}
