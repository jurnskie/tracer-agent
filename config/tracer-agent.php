<?php

return [

    /*
     | Turn collection off without removing the package.
     */
    'enabled' => env('TRACER_ENABLED', true),

    /*
     | The Tracer dashboard that receives this app's entries.
     */
    'endpoint' => env('TRACER_ENDPOINT', 'http://tracer.test/api/ingest'),

    /*
     | Token that identifies this app (and environment) to the dashboard.
     */
    'token' => env('TRACER_TOKEN'),

    /*
     | Seconds to wait for the dashboard before a batch is dropped.
     */
    'timeout' => env('TRACER_TIMEOUT', 2),

    /*
     | Database connections whose queries are not recorded. Statamic reports its flat-file (Stache) lookups as SQL
     | on a connection named "fake" while app.debug is on; they never reach a database.
     */
    'ignore_connections' => ['fake'],

    /*
     | Send the lines of source around the line that threw and around the first app frames of a stack trace.
     | Only the app's own files are read, never vendor code. Turn off to keep source code in the app.
     */
    'capture_source' => env('TRACER_CAPTURE_SOURCE', true),

    /*
     | Record cache reads, writes and forgets. Every operation is counted per request; misses, writes, forgets and
     | hits of 1 ms or more are sent with their key (at most 200 per request). Turn off when keys hold personal data.
     */
    'capture_cache' => env('TRACER_CAPTURE_CACHE', true),

    /*
     | Send one trace in N: 1 sends every request, job and command, 0.1 one in ten. The dashboard counts a kept trace
     | N times, so its totals stay right. A trace with an exception, a server error or a failed job is always sent,
     | and so is a request or job slower than keep_slower_than_ms. Set a route's own rate with the
     | Tracer\Agent\Http\Sample middleware: Sample::rate(0.1), Sample::always() or Sample::never().
     |
     | The Tracer panel can set these per environment, sample_routes included ("GET /health" => 0); what it sets
     | wins over the values here, and what it leaves empty keeps them.
     */
    'sample_rate' => env('TRACER_SAMPLE_RATE', 1.0),

    'keep_slower_than_ms' => env('TRACER_KEEP_SLOWER_THAN_MS', 1000),

    'sample_routes' => [],

];
