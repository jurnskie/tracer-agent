<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tracer\Agent\Tests\TestCase;
use Tracer\Agent\Watchers\RequestWatcher;

class RequestWatcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/reset-password/{token}', fn () => 'ok');
        $router->get('/invites/{invite_hash}/accept/{user}', fn () => 'ok');
    }

    /** @return array<string, mixed> */
    private function sentRequest(): array
    {
        return collect($this->sentEntries())->firstWhere('type', 'request');
    }

    public function test_a_404_that_matched_no_route_lands_in_one_group(): void
    {
        $this->get('/wp-login.php')->assertNotFound();
        $this->get('/.env')->assertNotFound();

        $routes = collect($this->sentEntries())->where('type', 'request')->pluck('payload.route')->all();
        $this->assertSame([RequestWatcher::NOT_FOUND_ROUTE, RequestWatcher::NOT_FOUND_ROUTE], $routes);
    }

    /** Statamic's /{segments?} serves every page, so pages are grouped by path; Glide's /img/{path} stays one group. */
    public function test_only_a_route_that_is_one_catch_all_parameter_is_grouped_by_path(): void
    {
        $this->app['router']->get('/img/{path}', fn () => 'image')->where('path', '.*');
        $this->app['router']->get('/{segments?}', fn () => 'page')->where('segments', '.*');

        $this->get('/img/asset/abc/photo.jpg')->assertOk();
        $this->get('/img/assets/logo.png')->assertOk();
        $this->get('/over-ons')->assertOk();

        $routes = collect($this->sentEntries())->where('type', 'request')->pluck('payload.route')->all();
        $this->assertSame(['/img/{path}', '/img/{path}', '/over-ons'], $routes);
    }

    public function test_secret_route_parameters_are_masked_in_the_uri(): void
    {
        $this->get('/reset-password/abc123secret')->assertOk();
        $this->assertSame('/reset-password/{token}', $this->sentRequest()['payload']['uri']);

        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);
        $this->get('/invites/f00d/accept/42')->assertOk();
        $uris = collect($this->sentEntries())->where('type', 'request')->pluck('payload.uri')->all();
        $this->assertContains('/invites/{invite_hash}/accept/42', $uris);
    }

    public function test_a_long_running_worker_measures_from_this_request_not_the_process_start(): void
    {
        if (! defined('LARAVEL_START')) {
            define('LARAVEL_START', microtime(true) - 3600);
        }
        $start = microtime(true) - 0.5;

        $this->call('GET', '/reset-password/x', server: ['REQUEST_TIME_FLOAT' => $start])->assertOk();

        $duration = $this->sentRequest()['duration_ms'];
        $this->assertGreaterThan(0, $duration);
        $this->assertLessThan(1500, $duration);
    }
}
