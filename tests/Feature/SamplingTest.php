<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tracer\Agent\Http\Sample;
use Tracer\Agent\Recorder;
use Tracer\Agent\Tests\TestCase;

class SamplingTest extends TestCase
{
    /** What the lottery answers: whether a trace kept one time in N is kept this time. */
    private bool $wins = false;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('tracer-agent.sample_rate', 0.1);
        $app['config']->set('tracer-agent.keep_slower_than_ms', 60_000);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);
        $this->app->make(Recorder::class)->useLottery(fn (int $every) => $every === 10 ? $this->wins : true);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/ok', function () {
            DB::select('select 1');

            return 'ok';
        });
        $router->get('/throws', fn () => throw new RuntimeException('boom'));
        $router->get('/answers-500', fn () => response('down', 500));
        $router->get('/always', fn () => 'ok')->middleware(Sample::always());
        $router->get('/never', fn () => throw new RuntimeException('still sent'))->middleware(Sample::never());
        $router->get('/never-ok', fn () => 'ok')->middleware(Sample::never());
    }

    public function test_a_trace_that_loses_the_lottery_sends_nothing(): void
    {
        $this->get('/ok')->assertOk();

        $this->assertSame([], $this->sentEntries());
    }

    public function test_a_trace_that_wins_is_sent_whole_with_every_entry_standing_for_ten(): void
    {
        $this->wins = true;

        $this->get('/ok')->assertOk();

        $this->assertSame(['query', 'request'], array_column($this->sentEntries(), 'type'));
        $this->assertSame([10, 10], array_column($this->sentEntries(), 'weight'));
    }

    public function test_exceptions_and_server_errors_are_always_sent_and_count_once(): void
    {
        $this->get('/throws')->assertServerError();
        $this->get('/answers-500')->assertServerError();

        $this->assertSame(['exception', 'request', 'request'], array_column($this->sentEntries(), 'type'));
        $this->assertSame([], array_column($this->sentEntries(), 'weight'));
    }

    public function test_a_slow_request_is_always_sent(): void
    {
        $this->app->make(Recorder::class)->sample(0.1, 0);

        $this->get('/ok')->assertOk();

        $this->assertSame(['query', 'request'], array_column($this->sentEntries(), 'type'));
        $this->assertArrayNotHasKey('weight', $this->sentEntries()[1]);
    }

    public function test_a_route_sets_its_own_rate_and_never_still_sends_its_errors(): void
    {
        $this->get('/always')->assertOk();
        $this->get('/never-ok')->assertOk();
        $this->get('/never')->assertServerError();

        $this->assertSame(['request', 'exception', 'request'], array_column($this->sentEntries(), 'type'));
        $requests = array_values(array_filter($this->sentEntries(), fn (array $entry) => $entry['type'] === 'request'));
        $this->assertSame(['/always', '/never'], array_map(fn (array $entry) => $entry['payload']['uri'], $requests));
    }
}
