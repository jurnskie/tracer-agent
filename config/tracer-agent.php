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

];
