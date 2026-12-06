<?php

namespace Tracer\Agent\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tracer\Agent\Lifecycle;

class LifecycleTest extends TestCase
{
    public function test_a_process_that_booted_for_the_request_starts_with_bootstrap(): void
    {
        $lifecycle = new Lifecycle;
        $lifecycle->booted(100.010);
        $lifecycle->controllerStarting(100.015);
        $lifecycle->preparingResponse(100.040);
        $lifecycle->responsePrepared(100.045);

        $this->assertSame([
            ['name' => 'bootstrap', 'offset_ms' => 0.0, 'duration_ms' => 10.0],
            ['name' => 'middleware', 'offset_ms' => 10.0, 'duration_ms' => 5.0],
            ['name' => 'controller', 'offset_ms' => 15.0, 'duration_ms' => 25.0],
            ['name' => 'render', 'offset_ms' => 40.0, 'duration_ms' => 5.0],
            ['name' => 'middleware', 'offset_ms' => 45.0, 'duration_ms' => 5.0],
        ], $this->rounded($lifecycle->phases(100.000, 100.050)));
    }

    public function test_a_worker_booted_before_the_request_has_no_bootstrap(): void
    {
        $lifecycle = new Lifecycle;
        $lifecycle->booted(50.0);

        $this->assertSame([['name' => 'middleware', 'offset_ms' => 0.0, 'duration_ms' => 20.0]], $this->rounded($lifecycle->phases(100.0, 100.020)));
    }

    public function test_reset_forgets_the_previous_request_of_a_worker(): void
    {
        $lifecycle = new Lifecycle;
        $lifecycle->controllerStarting(100.005);
        $lifecycle->preparingResponse(100.010);
        $lifecycle->reset();

        $this->assertSame(['middleware'], array_column($lifecycle->phases(200.0, 200.010), 'name'));
    }

    /** @param list<array{name: string, offset_ms: float, duration_ms: float}> $phases */
    private function rounded(array $phases): array
    {
        return array_map(fn (array $phase) => [...$phase, 'offset_ms' => round($phase['offset_ms'], 1), 'duration_ms' => round($phase['duration_ms'], 1)], $phases);
    }
}
