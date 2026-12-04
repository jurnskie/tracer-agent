<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tracer\Agent\Recorder;
use Tracer\Agent\Tests\Support\FailingJob;
use Tracer\Agent\Tests\Support\WorkingJob;
use Tracer\Agent\Tests\TestCase;

class WatchersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/orders/{order}', function () {
            DB::select('select 1');
            DB::select('select 2 where 1 = 1');

            return 'ok';
        });
        $router->get('/boom', fn () => throw new RuntimeException('route broke'));
    }

    /** @return list<array<string, mixed>> */
    private function ofType(string $type): array
    {
        return array_values(array_filter($this->sentEntries(), fn ($entry) => $entry['type'] === $type));
    }

    private function recordQuery(): void
    {
        $this->app->make(Recorder::class)
            ->record('query', ['sql' => 'select 1', 'connection' => 'testing', 'location' => null], 1.0);
    }

    public function test_a_request_with_two_queries_sends_one_batch_sharing_a_trace_id(): void
    {
        $this->get('/orders/7')->assertOk();

        $this->assertCount(1, $this->sentRequests());
        $sent = $this->sentRequests()[0];
        $this->assertSame('Bearer secret-token', $sent->header('Authorization')[0]);
        $this->assertSame('http://tracer.test/api/ingest', $sent->url());

        $entries = $this->sentEntries();
        $this->assertSame(['query', 'query', 'request'], array_column($entries, 'type'));
        $this->assertCount(1, array_unique(array_column($entries, 'trace_id')));
        $this->assertNotEmpty($entries[0]['trace_id']);

        foreach ($entries as $entry) {
            $this->assertSame(['type', 'trace_id', 'occurred_at', 'duration_ms', 'payload'], array_keys($entry));
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $entry['occurred_at']);
            $this->assertGreaterThanOrEqual(0, $entry['duration_ms']);
        }

        $this->assertSame('select 1', $entries[0]['payload']['sql']);
        $this->assertSame('testing', $entries[0]['payload']['connection']);
        $this->assertMatchesRegularExpression('/WatchersTest\.php:\d+$/', $entries[0]['payload']['location']);

        $this->assertSame([
            'method' => 'GET',
            'uri' => '/orders/7',
            'route' => '/orders/{order}',
            'status' => 200,
        ], $entries[2]['payload']);
    }

    public function test_an_exception_in_a_route_is_recorded_with_its_request(): void
    {
        $this->get('/boom')->assertServerError();

        $exception = $this->ofType('exception')[0];
        $request = $this->ofType('request')[0];

        $this->assertSame(RuntimeException::class, $exception['payload']['class']);
        $this->assertSame('route broke', $exception['payload']['message']);
        $this->assertIsInt($exception['payload']['line']);
        $this->assertNotEmpty($exception['payload']['trace']);
        $this->assertLessThanOrEqual(20, count($exception['payload']['trace']));
        $this->assertSame(500, $request['payload']['status']);
        $this->assertSame($exception['trace_id'], $request['trace_id']);
    }

    public function test_a_reported_exception_is_recorded(): void
    {
        report(new RuntimeException('reported'));
        $this->app->terminate();

        $this->assertSame('reported', $this->ofType('exception')[0]['payload']['message']);
    }

    public function test_a_processed_and_a_failed_job_each_send_their_own_batch(): void
    {
        WorkingJob::dispatch();

        try {
            FailingJob::dispatch();
            $this->fail('The failing job should throw.');
        } catch (RuntimeException) {
        }

        $batches = array_map(fn ($request) => $request->data()['entries'], $this->sentRequests());
        $this->assertCount(2, $batches);

        $this->assertSame(['query', 'job'], array_column($batches[0], 'type'));
        $this->assertSame([
            'name' => WorkingJob::class,
            'queue' => 'sync',
            'connection' => 'sync',
            'status' => 'processed',
            'attempt' => 1,
        ], $batches[0][1]['payload']);

        $failed = end($batches[1]);
        $this->assertSame('job', $failed['type']);
        $this->assertSame('failed', $failed['payload']['status']);
        $this->assertSame(FailingJob::class, $failed['payload']['name']);

        $this->assertNotSame($batches[0][0]['trace_id'], $batches[1][0]['trace_id']);
    }

    public function test_more_than_500_buffered_entries_are_sent_as_two_requests(): void
    {
        for ($i = 0; $i < 501; $i++) {
            $this->recordQuery();
        }

        $this->app->make(Recorder::class)->flush();

        $sizes = array_map(fn ($request) => count($request->data()['entries']), $this->sentRequests());
        $this->assertSame([500, 1], $sizes);
    }

    public function test_the_buffer_is_cleared_after_a_flush(): void
    {
        $this->recordQuery();
        $this->app->make(Recorder::class)->flush();
        $this->app->make(Recorder::class)->flush();

        $this->assertCount(1, $this->sentRequests());
    }

    public function test_a_server_error_from_the_dashboard_does_not_throw_and_drops_the_buffer(): void
    {
        Http::fake(['*' => Http::response('nope', 500)]);

        $this->get('/orders/1')->assertOk();
        $this->app->make(Recorder::class)->flush();

        $this->assertCount(1, $this->sentRequests());
    }

    public function test_a_connection_failure_does_not_throw_and_drops_the_buffer(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('timed out');
        });

        $this->get('/orders/1')->assertOk();
        $this->app->make(Recorder::class)->flush();

        $this->assertSame(1, $attempts);
    }

    public function test_the_payloads_can_be_captured_as_a_dashboard_fixture(): void
    {
        $target = getenv('TRACER_WRITE_FIXTURE');

        if (! $target) {
            $this->markTestSkipped('Set TRACER_WRITE_FIXTURE=<path> to refresh the dashboard fixture.');
        }

        $this->get('/orders/7');
        report(new RuntimeException('Fixture exception'));
        WorkingJob::dispatch();
        $this->app->make(Recorder::class)->flush();

        $entries = collect($this->sentEntries())->unique('type')->values()->all();

        $json = json_encode(['entries' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents($target, str_replace(dirname(__DIR__, 2), '/srv/agent', $json)."\n");

        $this->assertSame(['query', 'request', 'exception', 'job'], array_column($entries, 'type'));
    }
}
