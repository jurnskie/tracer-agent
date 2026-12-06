<?php

namespace Tracer\Agent\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tracer\Agent\Recorder;

/**
 * Route middleware that sets the sample rate of the request's trace, instead of tracer-agent.sample_rate:
 * Route::get(...)->middleware(Sample::rate(0.1)), Sample::always() or Sample::never(). A trace with an exception,
 * a server error or a slow request is sent whatever the rate.
 */
class Sample
{
    public function __construct(private readonly Recorder $recorder) {}

    public static function rate(float $rate): string
    {
        return static::class.':'.$rate;
    }

    public static function always(): string
    {
        return static::rate(1);
    }

    public static function never(): string
    {
        return static::rate(0);
    }

    public function handle(Request $request, Closure $next, string $rate = '1'): Response
    {
        $this->recorder->sampleTrace((float) $rate);

        return $next($request);
    }
}
