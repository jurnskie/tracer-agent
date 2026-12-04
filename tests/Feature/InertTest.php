<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tracer\Agent\Tests\TestCase;

class InertTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('tracer-agent.token', null);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/ping', function () {
            DB::select('select 1');

            return 'pong';
        });
    }

    public function test_without_a_token_nothing_is_registered_or_sent(): void
    {
        Http::fake();

        $this->get('/ping')->assertOk();
        $this->app->terminate();

        $this->assertFalse(Event::hasListeners(QueryExecuted::class));
        $this->assertFalse(Event::hasListeners(RequestHandled::class));
        Http::assertNothingSent();
    }
}
