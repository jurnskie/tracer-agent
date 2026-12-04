<?php

namespace Tracer\Agent\Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class WorkingJob implements ShouldQueue
{
    use Dispatchable;

    public function handle(): void
    {
        DB::select('select 2');
    }
}
