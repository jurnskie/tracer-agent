<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Tracer\Agent\Tests\TestCase;
use Tracer\Agent\Watchers\CacheWatcher;

class CacheWatcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/page', function () {
            Cache::put('settings', ['a' => 1], 60);
            foreach (range(1, 50) as $n) {
                Cache::get('settings');
            }
            Cache::get('missing:42');
            Cache::forget('settings');

            return 'ok';
        });
        $router->get('/forget-missing', function () {
            Cache::forget('never-written');
            Cache::forget('also-never-written');

            return 'ok';
        });
        $router->get('/busy', function () {
            foreach (range(1, CacheWatcher::MAX_ENTRIES + 25) as $n) {
                Cache::get("missing:$n");
            }

            return 'ok';
        });
    }

    /** @return list<array<string, mixed>> */
    private function ofType(string $type): array
    {
        return array_values(array_filter($this->sentEntries(), fn (array $entry) => $entry['type'] === $type));
    }

    public function test_misses_writes_and_forgets_are_recorded_and_fast_hits_only_counted(): void
    {
        $this->get('/page')->assertOk();

        $cache = $this->ofType('cache');
        $this->assertSame(['write', 'miss', 'forget'], array_column(array_column($cache, 'payload'), 'operation'));
        $this->assertSame('array', $cache[0]['payload']['store']);
        $this->assertSame('missing:42', $cache[1]['payload']['key']);
        $this->assertIsFloat($cache[1]['duration_ms']);

        $request = $this->ofType('request')[0];
        $this->assertSame($request['trace_id'], $cache[0]['trace_id']);
        $this->assertSame(50, $request['payload']['cache']['hits']);
        $this->assertSame(1, $request['payload']['cache']['misses']);
        $this->assertSame(1, $request['payload']['cache']['writes']);
        $this->assertGreaterThan(0, $request['payload']['cache']['ms']);
    }

    /** Laravel reports forgetting a key that is not there as failed; Statamic does that for every asset on a page. */
    public function test_forgetting_a_key_that_was_not_there_is_not_recorded(): void
    {
        $this->get('/forget-missing')->assertOk();

        $this->assertSame([], $this->ofType('cache'));
        $this->assertCount(1, $this->ofType('request'));
    }

    public function test_a_trace_records_at_most_max_entries_but_counts_every_operation(): void
    {
        $this->get('/busy')->assertOk();

        $this->assertCount(CacheWatcher::MAX_ENTRIES, $this->ofType('cache'));
        $this->assertSame(CacheWatcher::MAX_ENTRIES + 25, $this->ofType('request')[0]['payload']['cache']['misses']);
    }

    public function test_counts_start_again_for_the_next_request(): void
    {
        $this->get('/page')->assertOk();
        $this->get('/page')->assertOk();

        $requests = $this->ofType('request');
        $this->assertSame(50, $requests[1]['payload']['cache']['hits']);
    }

    protected function withoutCacheCapture($app): void
    {
        $app['config']->set('tracer-agent.capture_cache', false);
    }

    #[DefineEnvironment('withoutCacheCapture')]
    public function test_capture_can_be_turned_off(): void
    {
        $this->get('/page')->assertOk();

        $this->assertSame([], $this->ofType('cache'));
        $this->assertSame(0, $this->ofType('request')[0]['payload']['cache']['misses']);
    }
}
