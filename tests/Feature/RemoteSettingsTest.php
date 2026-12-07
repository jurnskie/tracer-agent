<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tracer\Agent\HttpTransport;
use Tracer\Agent\RemoteSettings;
use Tracer\Agent\Tests\TestCase;

class RemoteSettingsTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = $this->app->storagePath('framework/tracer-agent-settings.json');
        @unlink($this->path);
        @unlink($this->path.'.checked');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @unlink($this->path.'.checked');

        parent::tearDown();
    }

    protected function defineRoutes($router): void
    {
        $router->get('/ok', fn () => 'ok');
        $router->get('/health', fn () => 'ok');
    }

    /** @var array<string, mixed>|null what the dashboard answers; null until the fake is set up */
    private ?array $answer = null;

    /** @param  array<string, mixed>  $settings  the settings every following answer carries */
    private function dashboardAnswers(array $settings): void
    {
        if ($this->answer === null) {
            Http::fake(['*' => fn () => Http::response(['accepted' => 1, 'skipped' => 0, 'settings' => $this->answer], 202)]);
        }
        $this->answer = $settings;
    }

    public function test_settings_from_the_response_apply_at_once_and_are_kept_for_the_next_request(): void
    {
        $this->dashboardAnswers(['sample_rate' => 0.5, 'capture_source' => false, 'version' => str_repeat('a', 40)]);

        $this->get('/ok')->assertOk();

        $this->assertSame(0.5, config('tracer-agent.sample_rate'));
        $this->assertFalse(config('tracer-agent.capture_source'));

        // A new request boots with what the file holds.
        config(['tracer-agent.sample_rate' => 1.0]);
        $next = new RemoteSettings($this->app['config'], $this->path);
        $next->applyStored();
        $this->assertSame(0.5, config('tracer-agent.sample_rate'));
        $this->assertSame(str_repeat('a', 40), $next->version());
    }

    public function test_the_next_batch_tells_the_dashboard_which_settings_it_runs_with(): void
    {
        $this->dashboardAnswers(['version' => str_repeat('b', 40)]);

        $this->get('/ok')->assertOk();
        $this->get('/ok')->assertOk();

        $sent = array_map(fn (Request $request) => $request->header(HttpTransport::SETTINGS_HEADER)[0] ?? null, $this->sentRequests());
        $this->assertSame([null, str_repeat('b', 40)], $sent);
    }

    public function test_a_route_rate_from_the_panel_samples_that_route_only(): void
    {
        $this->dashboardAnswers(['routes' => [['route' => 'GET /health', 'rate' => 0]], 'version' => str_repeat('c', 40)]);
        $this->get('/ok')->assertOk();

        $this->get('/health')->assertOk();
        $this->get('/ok')->assertOk();

        $uris = collect($this->sentRequests())->flatMap(fn (Request $request) => $request->data()['entries'])->where('type', 'request')->pluck('payload.uri')->all();
        $this->assertSame(['/ok', '/ok'], $uris);
    }

    public function test_a_setting_the_panel_leaves_empty_or_clears_keeps_the_apps_own_value(): void
    {
        config(['tracer-agent.capture_cache' => false, 'tracer-agent.sample_rate' => 1.0]);
        $settings = new RemoteSettings($this->app['config'], $this->path);

        $settings->received(['sample_rate' => 0.2, 'version' => str_repeat('d', 40)]);
        $this->assertFalse(config('tracer-agent.capture_cache'));
        $this->assertSame(0.2, config('tracer-agent.sample_rate'));

        $settings->received(['version' => str_repeat('e', 40)]);
        $this->assertSame(1.0, config('tracer-agent.sample_rate'));
    }

    public function test_a_dropped_trace_asks_for_the_settings_at_most_once_a_minute(): void
    {
        $this->dashboardAnswers(['sample_rate' => 0, 'version' => str_repeat('f', 40)]);
        $this->get('/ok')->assertOk();
        $this->assertSame(0, config('tracer-agent.sample_rate'));

        // The panel turns sampling back up: dropped traces send nothing, so the agent asks for it.
        $this->dashboardAnswers(['version' => str_repeat('0', 40)]);
        $this->get('/ok')->assertOk();
        $this->get('/ok')->assertOk();

        $this->assertCount(1, $this->settingsChecks());
        $this->assertSame(str_repeat('f', 40), $this->settingsChecks()[0]->header(HttpTransport::SETTINGS_HEADER)[0]);
        $this->assertSame(1.0, (float) config('tracer-agent.sample_rate'));
        $this->assertCount(2, $this->sentRequests(), 'the trace before the check was dropped, the one after it sent again');

        // A minute later the next dropped trace may ask again.
        $this->dashboardAnswers(['sample_rate' => 0, 'version' => str_repeat('1', 40)]);
        $this->get('/ok')->assertOk();
        $this->get('/ok')->assertOk();
        touch($this->path.'.checked', time() - RemoteSettings::CHECK_SECONDS);
        $this->get('/ok')->assertOk();
        $this->assertCount(2, $this->settingsChecks());
    }
}
