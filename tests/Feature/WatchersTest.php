<?php

namespace Tracer\Agent\Tests\Feature;

use Exception;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\View\ViewException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use RuntimeException;
use Tracer\Agent\Location;
use Tracer\Agent\Recorder;
use Tracer\Agent\Tests\Support\FailingJob;
use Tracer\Agent\Tests\Support\WorkerJob;
use Tracer\Agent\Tests\Support\WorkingJob;
use Tracer\Agent\Tests\TestCase;
use Tracer\Agent\Watchers\ExceptionWatcher;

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
        $router->get('/checkout', function () {
            WorkingJob::dispatch();

            return 'ok';
        });
        $router->post('/api/ingest', function () {
            DB::select('select 1');

            return 'ok';
        });
        $router->get('/boom', fn () => throw new RuntimeException('route broke', 7));
        $router->get('/broken-view', fn () => throw new ViewException(
            'Undefined variable $order (View: '.base_path('resources/views/orders/show.blade.php').')', 0, 1, storage_path('framework/views/abc.php'), 3,
            new InvalidArgumentException('Undefined variable $order'),
        ));
        $router->get('/{segments?}', fn (?string $segments = null) => $segments === 'missing' ? abort(404) : 'page')->where('segments', '.*');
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

        $request = $entries[2]['payload'];
        $this->assertIsInt($request['memory']);
        $this->assertGreaterThan(0, $request['memory']);
        $this->assertSame(['middleware', 'controller', 'render', 'middleware', 'sending', 'terminating'], array_column($request['phases'], 'name'));
        unset($request['memory'], $request['phases']);
        $this->assertSame([
            'method' => 'GET',
            'uri' => '/orders/7',
            'route' => '/orders/{order}',
            'action' => 'Closure',
            'status' => 200,
            'queries' => 2,
            'jobs_queued' => 0,
            'cache' => ['hits' => 0, 'misses' => 0, 'writes' => 0, 'ms' => 0.0],
        ], $request);
    }

    #[Test]
    public function a_request_counts_the_jobs_it_pushed_onto_a_queue_but_not_the_ones_it_ran_in_sync(): void
    {
        $recorder = $this->app->make(Recorder::class);
        $queue = $this->app['queue']->connection('sync');
        $push = fn (string $connection) => (fn () => $this->setConnectionName($connection)->createPayload(new WorkingJob, 'default'))->call($queue);

        $push('redis');
        $push('redis');
        $push('sync');

        $this->assertSame(['queries' => 0, 'jobs_queued' => 2, 'cache' => ['hits' => 0, 'misses' => 0, 'writes' => 0, 'ms' => 0.0]], $recorder->counts());

        $recorder->flush();

        $this->assertSame(['queries' => 0, 'jobs_queued' => 0, 'cache' => ['hits' => 0, 'misses' => 0, 'writes' => 0, 'ms' => 0.0]], $recorder->counts());
    }

    #[Test]
    public function a_worker_job_sends_its_own_queries_and_peak_memory_and_a_sync_job_none(): void
    {
        $this->recordQuery();
        $this->app->make(Recorder::class)->flush();

        $job = $this->workerJob(WorkingJob::class);
        event(new JobProcessing('redis', $job));
        DB::select('select 1');
        DB::select('select 2');
        event(new JobProcessed('redis', $job));
        event(new Looping('redis', 'default'));

        $this->get('/checkout')->assertOk();
        $this->app->terminate();

        [$worker, $sync] = $this->ofType('job');
        $this->assertSame(2, $worker['payload']['queries']);
        $this->assertSame(0, $worker['payload']['jobs_queued']);
        $this->assertGreaterThan(0, $worker['payload']['memory']);
        $this->assertArrayNotHasKey('queries', $sync['payload']);
        $this->assertArrayNotHasKey('memory', $sync['payload']);
    }

    public function test_pages_of_a_catch_all_route_are_grouped_by_path_and_not_found_paths_by_route(): void
    {
        $this->get('/blog/hello-world')->assertOk();
        $this->get('/missing')->assertNotFound();

        $this->assertSame(['/blog/hello-world', '/{segments?}'], array_map(fn ($entry) => $entry['payload']['route'], $this->ofType('request')));
    }

    public function test_queries_on_an_ignored_connection_are_not_recorded(): void
    {
        $this->app['config']->set('database.connections.fake', ['driver' => 'sqlite', 'database' => ':memory:']);

        DB::connection('fake')->select('select 1');
        DB::select('select 2');
        $this->app->terminate();

        $this->assertSame(['select 2'], array_map(fn ($entry) => $entry['payload']['sql'], $this->ofType('query')));
    }

    public function test_an_exception_in_a_route_is_recorded_with_its_request(): void
    {
        $this->get('/boom')->assertServerError();

        $exception = $this->ofType('exception')[0];
        $request = $this->ofType('request')[0];

        $this->assertSame(RuntimeException::class, $exception['payload']['class']);
        $this->assertSame('route broke', $exception['payload']['message']);
        $this->assertSame('7', $exception['payload']['code']);
        $this->assertIsInt($exception['payload']['line']);
        $this->assertStringEndsWith('tests/Feature/WatchersTest.php:'.$exception['payload']['line'], $exception['payload']['location']);
        $this->assertNotEmpty($exception['payload']['trace']);
        $this->assertLessThanOrEqual(20, count($exception['payload']['trace']));
        $this->assertSame(500, $request['payload']['status']);
        $this->assertSame($exception['trace_id'], $request['trace_id']);
    }

    #[Test]
    public function a_view_exception_is_recorded_as_its_cause_located_at_the_view(): void
    {
        $this->get('/broken-view')->assertServerError();

        $payload = $this->ofType('exception')[0]['payload'];

        $this->assertSame(InvalidArgumentException::class, $payload['class']);
        $this->assertSame('Undefined variable $order', $payload['message']);
        $this->assertSame('resources/views/orders/show.blade.php', $payload['location']);
    }

    #[Test]
    public function paths_inside_the_app_are_sent_relative_to_its_base_path(): void
    {
        $root = dirname(__DIR__, 2);
        $recorder = $this->app->make(Recorder::class);
        $watcher = new ExceptionWatcher($recorder, new Location($root, $root.'/public', $root.'/vendor'));

        $watcher->handle(new MessageLogged('error', 'reported', ['exception' => new RuntimeException('reported')]));
        $recorder->flush();

        $payload = $this->ofType('exception')[0]['payload'];

        $this->assertSame('tests/Feature/WatchersTest.php', $payload['file']);
        $this->assertSame('tests/Feature/WatchersTest.php:'.$payload['line'], $payload['location']);
        $this->assertStringNotContainsString(dirname(__DIR__, 2), json_encode($payload['trace']));
    }

    public function test_a_reported_exception_is_recorded(): void
    {
        report(new RuntimeException('reported'));
        $this->app->terminate();

        $this->assertSame('reported', $this->ofType('exception')[0]['payload']['message']);
    }

    public function test_a_sync_job_dispatched_in_a_request_stays_in_the_request_trace(): void
    {
        $this->get('/checkout')->assertOk();
        $this->app->terminate();

        $this->assertCount(1, $this->sentRequests());
        $this->assertSame(['query', 'job', 'request'], array_column($this->sentEntries(), 'type'));
        $this->assertCount(1, array_unique(array_column($this->sentEntries(), 'trace_id')));
        $this->assertSame([
            'name' => WorkingJob::class,
            'queue' => 'sync',
            'connection' => 'sync',
            'status' => 'processed',
            'attempt' => 1,
        ], $this->ofType('job')[0]['payload']);
    }

    public function test_a_failed_sync_job_is_recorded_as_failed(): void
    {
        try {
            FailingJob::dispatch();
            $this->fail('The failing job should throw.');
        } catch (RuntimeException) {
        }

        $this->app->make(Recorder::class)->flush();

        $payload = $this->ofType('job')[0]['payload'];
        $this->assertSame('failed', $payload['status']);
        $this->assertSame(['class' => RuntimeException::class, 'message' => 'job broke'], $payload['error']);
    }

    public function test_each_worker_job_is_its_own_trace_including_the_exception_reported_after_it_failed(): void
    {
        $first = $this->workerJob(WorkingJob::class);
        event(new JobProcessing('redis', $first));
        DB::select('select 1');
        event(new JobProcessed('redis', $first));

        $second = $this->workerJob(FailingJob::class);
        $exception = new RuntimeException('job broke');
        event(new JobProcessing('redis', $second));
        event(new JobFailed('redis', $second, $exception));
        report($exception);
        event(new Looping('redis', 'default'));

        $batches = array_map(fn ($request) => $request->data()['entries'], $this->sentRequests());
        $this->assertCount(2, $batches);
        $this->assertSame(['query', 'job'], array_column($batches[0], 'type'));
        $this->assertSame(['job', 'exception'], array_column($batches[1], 'type'));
        $this->assertSame('failed', $batches[1][0]['payload']['status']);
        $this->assertSame('redis', $batches[1][0]['payload']['connection']);
        $this->assertCount(1, array_unique(array_column($batches[1], 'trace_id')));
        $this->assertNotSame($batches[0][0]['trace_id'], $batches[1][0]['trace_id']);
    }

    /** @param  array<string, mixed>  $payload */
    private function workerJob(string $class, array $payload = []): WorkerJob
    {
        return new WorkerJob($this->app, json_encode(['displayName' => $class, 'job' => $class] + $payload), 'redis', 'default');
    }

    public function test_a_sync_job_on_a_connection_with_another_name_stays_in_the_trace(): void
    {
        $this->app->make(Recorder::class)->record('query', ['sql' => 'select 1', 'connection' => 'testing', 'location' => null], 1.0);
        $job = new SyncJob($this->app, json_encode(['displayName' => WorkingJob::class, 'job' => WorkingJob::class]), 'local', 'default');

        event(new JobProcessing('local', $job));
        event(new JobProcessed('local', $job));
        $this->app->make(Recorder::class)->flush();

        $this->assertCount(1, $this->sentRequests());
        $this->assertCount(1, array_unique(array_column($this->sentEntries(), 'trace_id')));
    }

    public function test_a_job_released_back_onto_the_queue_is_recorded_as_released(): void
    {
        $job = $this->workerJob(WorkingJob::class);
        event(new JobProcessing('redis', $job));
        $job->release(10);
        event(new JobProcessed('redis', $job));
        event(new Looping('redis', 'default'));

        $this->assertSame('released', $this->ofType('job')[0]['payload']['status']);
    }

    public function test_queries_and_jobs_are_placed_at_their_start(): void
    {
        $job = $this->workerJob(WorkingJob::class);
        $before = microtime(true);
        event(new JobProcessing('redis', $job));
        usleep(20_000);
        event(new QueryExecuted('select 1', [], 15.0, DB::connection()));
        event(new JobProcessed('redis', $job));
        event(new Looping('redis', 'default'));

        $at = fn (array $entry) => Carbon::parse($entry['occurred_at'])->getPreciseTimestamp(3) / 1000;
        $query = $this->ofType('query')[0];
        $this->assertEqualsWithDelta($at($query) + $query['duration_ms'] / 1000, microtime(true), 0.05);
        $this->assertEqualsWithDelta($before, $at($this->ofType('job')[0]), 0.01);
    }

    public function test_exception_files_are_relative_to_the_base_path_and_long_messages_are_cut(): void
    {
        $exception = new RuntimeException(str_repeat('m', 6000));
        (new ReflectionProperty(Exception::class, 'file'))->setValue($exception, base_path('app/Billing.php'));

        report($exception);
        $this->app->terminate();

        $payload = $this->ofType('exception')[0]['payload'];
        $this->assertSame('app/Billing.php', $payload['file']);
        $this->assertLessThanOrEqual(5003, mb_strlen($payload['message']));
    }

    #[Test]
    public function a_worker_job_is_sent_with_the_trace_that_queued_it_as_its_parent(): void
    {
        $recorder = $this->app->make(Recorder::class);
        $queuedBy = $recorder->traceId();
        $payload = json_decode((fn () => $this->createPayload(new WorkingJob, 'default'))->call($this->app['queue']->connection('sync')), true);
        $recorder->flush();

        $this->assertSame($queuedBy, $payload['tracer']['parent_trace_id']);

        $job = $this->workerJob(WorkingJob::class, ['tracer' => $payload['tracer']]);
        event(new JobProcessing('redis', $job));
        event(new JobProcessed('redis', $job));
        event(new Looping('redis', 'default'));

        $entry = $this->ofType('job')[0];
        $this->assertSame($queuedBy, $entry['parent_trace_id']);
        $this->assertNotSame($queuedBy, $entry['trace_id']);
    }

    #[Test]
    public function a_worker_job_queued_without_a_trace_and_a_sync_job_have_no_parent(): void
    {
        $job = $this->workerJob(WorkingJob::class);
        event(new JobProcessing('redis', $job));
        event(new JobProcessed('redis', $job));
        event(new Looping('redis', 'default'));

        $this->get('/checkout')->assertOk();
        $this->app->terminate();

        $this->assertCount(2, $this->ofType('job'));
        foreach ($this->ofType('job') as $entry) {
            $this->assertArrayNotHasKey('parent_trace_id', $entry);
        }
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

    public function test_an_unreachable_dashboard_costs_one_attempt_however_many_batches_wait(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('timed out');
        });

        for ($i = 0; $i < 1200; $i++) {
            $this->recordQuery();
        }
        $this->app->make(Recorder::class)->flush();

        $this->assertSame(1, $attempts);
    }

    public function test_a_full_buffer_is_sent_before_the_flush_and_keeps_its_trace(): void
    {
        for ($i = 0; $i < Recorder::MAX_BUFFER + 1; $i++) {
            $this->recordQuery();
        }

        $this->assertCount(Recorder::MAX_BUFFER / Recorder::BATCH_SIZE, $this->sentRequests());

        $this->app->make(Recorder::class)->flush();

        $this->assertCount(Recorder::MAX_BUFFER / Recorder::BATCH_SIZE + 1, $this->sentRequests());
        $this->assertCount(1, array_unique(array_column($this->sentEntries(), 'trace_id')));
    }

    public function test_ingest_requests_and_their_queries_are_not_recorded(): void
    {
        $this->withHeader('X-Tracer-Agent', '1')->get('/orders/7')->assertOk();
        $this->app->terminate();
        $this->assertSame([], $this->sentRequests());

        $this->flushHeaders();
        $this->post('/api/ingest')->assertOk();
        $this->app->terminate();
        $this->assertSame([], $this->sentRequests());

        $this->get('/orders/7')->assertOk();
        $this->assertSame(['query', 'query', 'request'], array_column($this->sentEntries(), 'type'));
    }

    public function test_requests_carry_the_agent_header(): void
    {
        $this->get('/orders/7')->assertOk();

        $this->assertSame('1', $this->sentRequests()[0]->header('X-Tracer-Agent')[0]);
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
