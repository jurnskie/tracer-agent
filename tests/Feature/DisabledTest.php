<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tracer\Agent\Tests\TestCase;

class DisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('tracer-agent.enabled', false);
    }

    public function test_when_disabled_nothing_is_registered_or_sent(): void
    {
        Http::fake();

        $this->get('/')->assertNotFound();
        $this->app->terminate();

        $this->assertFalse(Event::hasListeners(QueryExecuted::class));
        Http::assertNothingSent();
    }
}
