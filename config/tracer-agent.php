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

];
