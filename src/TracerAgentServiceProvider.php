<?php

namespace Tracer\Agent;

use Illuminate\Support\ServiceProvider;

class TracerAgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tracer-agent.php', 'tracer-agent');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/tracer-agent.php' => config_path('tracer-agent.php'),
        ], 'tracer-agent-config');
    }
}
