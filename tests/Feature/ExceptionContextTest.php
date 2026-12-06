<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tracer\Agent\Recorder;
use Tracer\Agent\Tests\Support\FailingJob;
use Tracer\Agent\Tests\Support\WorkerJob;
use Tracer\Agent\Tests\TestCase;

class ExceptionContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*' => Http::response(['accepted' => 1], 202)]);
    }

    protected function defineRoutes($router): void
    {
        $router->get('/unhandled', fn () => throw new RuntimeException('nobody caught me'));
        $router->get('/deep', fn () => self::explode());
        $router->get('/abort-500', fn () => abort(500, 'down for a moment'));
        $router->get('/abort-404', fn () => abort(404));
        $router->get('/handled', function () {
            report(new RuntimeException('caught and reported'));

            return 'ok';
        });
    }

    public static function explode(): never
    {
        throw new RuntimeException('thrown one call deep');
    }

    /** @return list<array<string, mixed>> */
    private function exceptions(): array
    {
        return array_values(array_filter($this->sentEntries(), fn (array $entry) => $entry['type'] === 'exception'));
    }

    public function test_an_exception_that_became_the_response_is_unhandled(): void
    {
        $this->get('/unhandled')->assertServerError();

        $this->assertFalse($this->exceptions()[0]['payload']['handled']);
    }

    /** Laravel does not report an HttpException, so a server error from abort(500) would leave no issue behind. */
    public function test_a_server_error_rendered_from_an_unreported_exception_is_recorded_once_as_unhandled(): void
    {
        $this->get('/abort-500')->assertServerError();
        $this->get('/unhandled')->assertServerError();
        $this->get('/abort-404')->assertNotFound();

        $exceptions = $this->exceptions();
        $this->assertCount(2, $exceptions);
        $this->assertSame(HttpException::class, $exceptions[0]['payload']['class']);
        $this->assertSame('down for a moment', $exceptions[0]['payload']['message']);
        $this->assertFalse($exceptions[0]['payload']['handled']);
        $this->assertSame(RuntimeException::class, $exceptions[1]['payload']['class']);
    }

    public function test_the_503_of_maintenance_mode_is_not_recorded(): void
    {
        $this->app->maintenanceMode()->activate([]);

        try {
            $this->get('/abort-500')->assertServiceUnavailable();
        } finally {
            $this->app->maintenanceMode()->deactivate();
        }

        $this->assertSame([], $this->exceptions());
    }

    public function test_an_exception_reported_by_the_app_itself_is_handled(): void
    {
        $this->get('/handled')->assertOk();

        $this->assertTrue($this->exceptions()[0]['payload']['handled']);
    }

    public function test_an_exception_that_failed_a_worker_job_is_unhandled(): void
    {
        $job = new WorkerJob($this->app, json_encode(['displayName' => FailingJob::class, 'job' => FailingJob::class]), 'redis', 'default');
        $exception = new RuntimeException('job broke');

        event(new JobProcessing('redis', $job));
        event(new JobExceptionOccurred('redis', $job, $exception));
        event(new JobFailed('redis', $job, $exception));
        report($exception);
        event(new Looping('redis', 'default'));

        $this->assertFalse($this->exceptions()[0]['payload']['handled']);
    }

    public function test_outside_a_request_or_job_it_is_not_known_whether_it_was_handled(): void
    {
        report(new RuntimeException('from a command'));
        $this->app->make(Recorder::class)->flush();

        $this->assertNull($this->exceptions()[0]['payload']['handled']);
    }

    public function test_the_throw_site_and_app_frames_carry_their_source_lines(): void
    {
        $this->get('/deep');

        $payload = $this->exceptions()[0]['payload'];
        $source = $payload['source'];
        $this->assertSame($payload['line'] - 5, $source['start']);
        $this->assertCount(11, $source['lines']);
        $this->assertStringContainsString("throw new RuntimeException('thrown one call deep')", $source['lines'][5]);

        $withSource = array_filter($payload['trace'], fn (array $frame) => isset($frame['source']));
        $this->assertNotEmpty($withSource);
        $this->assertStringContainsString('self::explode()', array_values($withSource)[0]['source']['lines'][5]);
        $this->assertLessThanOrEqual(5, count($withSource));
        foreach ($withSource as $frame) {
            $this->assertStringNotContainsString('/vendor/', $frame['file']);
        }
    }

    public function test_source_lines_can_be_turned_off(): void
    {
        config(['tracer-agent.capture_source' => false]);

        $this->get('/deep');

        $payload = $this->exceptions()[0]['payload'];
        $this->assertArrayNotHasKey('source', $payload);
        $this->assertSame([], array_filter($payload['trace'], fn (array $frame) => isset($frame['source'])));
    }
}
