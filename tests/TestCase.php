<?php

namespace Tracer\Agent\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;
use Tracer\Agent\HttpTransport;
use Tracer\Agent\TracerAgentServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [TracerAgentServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('tracer-agent.endpoint', 'http://tracer.test/api/ingest');
        $app['config']->set('tracer-agent.token', 'secret-token');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('database.default', 'testing');
    }

    /** @return list<Request> the agent's ingest requests, not the ones the app itself made */
    protected function sentRequests(): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => $request->hasHeader(HttpTransport::HEADER) && $request->method() === 'POST')
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    protected function sentEntries(): array
    {
        return collect($this->sentRequests())->flatMap(fn (Request $request) => $request->data()['entries'])->all();
    }

    /** @return list<Request> the agent's requests for its settings alone */
    protected function settingsChecks(): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => $request->hasHeader(HttpTransport::HEADER) && $request->method() === 'GET')
            ->values()
            ->all();
    }
}
