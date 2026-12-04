<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;

interface Watcher
{
    public function register(Dispatcher $events): void;
}
