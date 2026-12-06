<?php

namespace Tracer\Agent\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tracer\Agent\Tests\TestCase;

class OutgoingRequestWatcherTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            'tracer.test/*' => Http::response(['accepted' => 1], 202),
            'api.stripe.com/*' => function () {
                usleep(15_000);

                return Http::response(['id' => 'pi_1'], 201);
            },
            'down.example/*' => Http::failedConnection('Could not resolve host'),
            '*' => Http::response('oops', 503),
        ]);
    }

    protected function defineRoutes($router): void
    {
        $router->post('/checkout', function () {
            Http::withBasicAuth('sk_live', '')->post('https://user:pass@api.stripe.com/v1/payment_intents?expand=charges&key=secret', ['amount' => 100]);

            return 'ok';
        });
        $router->get('/flaky', function () {
            Http::get('https://flaky.example/status');
            rescue(fn () => Http::get('https://down.example/ping'), report: false);

            return 'ok';
        });
    }

    /** @return list<array<string, mixed>> */
    private function outgoing(): array
    {
        return array_values(array_filter($this->sentEntries(), fn (array $entry) => $entry['type'] === 'outgoing_request'));
    }

    public function test_an_outgoing_request_joins_the_trace_of_the_request_that_made_it(): void
    {
        $this->post('/checkout')->assertOk();

        $entries = $this->sentEntries();
        $this->assertSame(['outgoing_request', 'request'], array_column($entries, 'type'));
        $this->assertCount(1, array_unique(array_column($entries, 'trace_id')));

        $outgoing = $entries[0];
        $this->assertSame('POST', $outgoing['payload']['method']);
        $this->assertSame('https://api.stripe.com/v1/payment_intents', $outgoing['payload']['url']);
        $this->assertSame('api.stripe.com', $outgoing['payload']['host']);
        $this->assertSame(201, $outgoing['payload']['status']);
        $this->assertMatchesRegularExpression('/OutgoingRequestWatcherTest\.php:\d+$/', $outgoing['payload']['location']);
        $this->assertGreaterThanOrEqual(14, $outgoing['duration_ms']);
    }

    public function test_the_query_string_and_credentials_never_leave_the_app(): void
    {
        $this->post('/checkout')->assertOk();

        $encoded = json_encode($this->outgoing());
        $this->assertStringNotContainsString('secret', $encoded);
        $this->assertStringNotContainsString('pass', $encoded);
        $this->assertStringNotContainsString('sk_live', $encoded);
    }

    public function test_server_errors_keep_their_status_and_failed_connections_have_none(): void
    {
        $this->get('/flaky')->assertOk();

        $outgoing = $this->outgoing();
        $this->assertSame(['flaky.example', 'down.example'], array_column(array_column($outgoing, 'payload'), 'host'));
        $this->assertSame(503, $outgoing[0]['payload']['status']);
        $this->assertNull($outgoing[1]['payload']['status']);
    }

    public function test_the_agent_does_not_record_its_own_ingest_requests(): void
    {
        $this->post('/checkout')->assertOk();
        $this->post('/checkout')->assertOk();

        $hosts = array_column(array_column($this->outgoing(), 'payload'), 'host');
        $this->assertNotContains('tracer.test', $hosts);
        $this->assertCount(2, Http::recorded(fn (Request $request) => str_contains($request->url(), 'tracer.test')));
    }
}
