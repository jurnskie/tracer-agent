<?php

namespace Tracer\Agent\Http;

use Closure;
use Illuminate\Http\Request;
use Tracer\Agent\Lifecycle;

/** Appended to every matched route as its innermost middleware, so it runs right before the controller. */
class MarkController
{
    public function __construct(private readonly Lifecycle $lifecycle) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $this->lifecycle->controllerStarting();

        return $next($request);
    }
}
