<?php

namespace Tracer\Agent\Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use RuntimeException;

class FailingJob implements ShouldQueue
{
    use Dispatchable;

    public function handle(): void
    {
        throw new RuntimeException('job broke');
    }
}
