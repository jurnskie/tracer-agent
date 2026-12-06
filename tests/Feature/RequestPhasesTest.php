<?php

namespace Tracer\Agent\Tests\Feature;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tracer\Agent\Tests\TestCase;

class RequestPhasesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/slow-controller', function () {
            usleep(30_000);

            return 'ok';
        });
        $router->get('/denied', fn () => 'never')->middleware(DenyAll::class);
        $router->get('/throws', function () {
            usleep(10_000);
            throw new \RuntimeException('boom');
        });
    }

    /** @return list<array{name: string, offset_ms: float, duration_ms: float}> */
    private function phases(): array
    {
        $request = collect($this->sentEntries())->firstWhere('type', 'request');

        return $request['payload']['phases'];
    }

    public function test_a_request_is_split_into_middleware_controller_render_and_middleware(): void
    {
        $this->get('/slow-controller')->assertOk();

        $phases = $this->phases();
        $this->assertSame(['middleware', 'controller', 'render', 'middleware'], array_column($phases, 'name'));
        $controller = $phases[1];
        $this->assertGreaterThanOrEqual(29, $controller['duration_ms']);
    }

    public function test_the_phases_follow_each_other_without_gaps_and_add_up_to_the_request(): void
    {
        $this->get('/slow-controller')->assertOk();

        $phases = $this->phases();
        $request = collect($this->sentEntries())->firstWhere('type', 'request');
        $cursor = $phases[0]['offset_ms'];
        foreach ($phases as $phase) {
            $this->assertEqualsWithDelta($cursor, $phase['offset_ms'], 0.01);
            $this->assertGreaterThanOrEqual(0, $phase['duration_ms']);
            $cursor = $phase['offset_ms'] + $phase['duration_ms'];
        }
        $this->assertEqualsWithDelta($request['duration_ms'], $cursor, 0.05);
    }

    public function test_a_request_stopped_by_middleware_has_no_controller_phase(): void
    {
        $this->get('/denied')->assertForbidden();

        $this->assertSame(['middleware'], array_column($this->phases(), 'name'));
    }

    /** The route pipeline renders the exception, so the controller phase lasts until the router prepares that response. */
    public function test_a_controller_that_throws_keeps_its_time_in_the_controller_phase(): void
    {
        $this->get('/throws')->assertServerError();

        $phases = $this->phases();
        $this->assertSame(['middleware', 'controller'], array_slice(array_column($phases, 'name'), 0, 2));
        $this->assertGreaterThanOrEqual(9, $phases[1]['duration_ms']);
    }

    public function test_an_unmatched_path_is_all_middleware(): void
    {
        $this->get('/nowhere')->assertNotFound();

        $this->assertSame(['middleware'], array_column($this->phases(), 'name'));
    }

    public function test_the_marker_is_added_to_a_route_once_however_often_it_runs(): void
    {
        $this->get('/slow-controller');
        $this->get('/slow-controller');

        $route = $this->app['router']->getRoutes()->match(Request::create('/slow-controller'));
        $markers = array_filter($route->gatherMiddleware(), fn ($m) => str_contains($m, 'MarkController'));
        $this->assertCount(1, $markers);
    }
}

class DenyAll
{
    public function handle(Request $request, Closure $next)
    {
        abort(403);
    }
}
