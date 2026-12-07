# Tracer agent

A Laravel package that watches a monitored app and sends what it sees to a Tracer dashboard. It records five kinds of entries: requests, exceptions, database queries, queue jobs and outgoing HTTP requests. Entries from one request or one job share a trace id.

## Install

The package is not on Packagist. It lives in `packages/tracer-agent` of jurnskie/tracer, and a GitHub Action mirrors that folder to the public repository jurnskie/tracer-agent, because Composer installs a VCS package only from a repository root. Never push to the mirror directly.

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/jurnskie/tracer-agent" }
    ]
}
```

The repository is public, so Composer needs no credentials, also on a CI runner. For local development against a checkout use `{ "type": "path", "url": "../tracer/packages/tracer-agent" }` instead.

To release a version, tag the monorepo with `agent-v1.0.0`; the mirror receives it as `v1.0.0`. Without a tag, require `jurnskie/tracer-agent:dev-main`.

```bash
composer require jurnskie/tracer-agent:dev-main
```

Laravel discovers the service provider on its own. Then set two variables in the app's `.env`:

```
TRACER_ENDPOINT=https://tracer.example.com/api/ingest
TRACER_TOKEN=<token printed by php artisan tracer:environment on the dashboard>
```

Optional settings:

- `TRACER_ENABLED=false` turns collection off.
- `TRACER_TIMEOUT=2` is the number of seconds to wait for the dashboard before a batch is dropped.
- `TRACER_SAMPLE_RATE=1` sends every trace; `0.1` sends one in ten (the rate is rounded to one in N, at most 1000). The decision is made when the trace ends, so a trace with an exception, a server error or a failed job is always sent, and so is a request or job slower than `TRACER_KEEP_SLOWER_THAN_MS` (1000). The entries of a trace kept one time in N go out with `weight` N, and the dashboard counts them N times, so its totals and rates stay right. Set a route's own rate with the middleware: `->middleware(Sample::rate(0.1))`, `Sample::always()` or `Sample::never()` (`Tracer\Agent\Http\Sample`); `never` still sends the traces that are always kept.
- The same settings can be set per environment in the Tracer panel (Settings, Sites, Agent settings): sample rate, the slow threshold, routes with their own rate (as Requests names them, such as `GET /health`), and whether cache keys and source lines are sent. Every ingest response carries them; the agent applies them from its next trace and keeps them in `storage/framework/tracer-agent-settings.json` for the next request. A trace that sampling drops sends nothing and so brings no answer: the agent then asks the endpoint for the settings alone (a GET), at most once a minute across all its processes, so a rate turned back up arrives within about a minute. A setting left empty in the panel keeps the app's own config. Turning cache capture on or off takes the next request, or a queue worker restart.

To change the defaults in a config file, run `php artisan vendor:publish --tag=tracer-agent-config`.

Do not install the agent in the dashboard itself. As a safeguard the agent marks its batches with an `X-Tracer-Agent` header and ignores requests that carry it or go to the configured ingest path, queries included.

## Behaviour

- With `TRACER_ENABLED=false` or an empty `TRACER_TOKEN` the agent registers nothing.
- Entries are buffered in memory and sent at the end of the HTTP request or console command, and after each queue job. A batch holds at most 500 entries. Larger buffers go out as several requests. Once 5000 entries wait, a long command or worker run sends them before it ends.
- A job on a queue worker is its own trace, sent when the worker picks up the next job or stops. A sync job, on whatever connection name, stays part of the request or command that dispatched it. A job put back on the queue is recorded as `released`. A failed job sends `error` with the class and message of the exception that failed it, so the dashboard can say why even when the code that dispatched it caught the exception (Statamic's `assets:generate-presets` does).
- Every queued job's payload carries the trace that queued it, under the `tracer` key. A job run on a queue worker is sent with that trace as its `parent_trace_id`, so the dashboard links the job to the request, command or job that queued it.
- A request and a job run on a queue worker send what they did: `queries` (the queries recorded in their trace), `jobs_queued` (jobs pushed onto a queue other than `sync`) and `memory` (peak memory in bytes, from `memory_get_peak_usage(true)`). The peak is reset when a worker picks up a job and when Octane hands over a request, so a long-lived process does not report an earlier peak. A sync job sends none of these: they count towards the trace it runs in.
- Sending is best effort. If the dashboard is down, slow or answers with an error, the batch is dropped and the app carries on. The agent never retries, and when the dashboard cannot be reached it skips the remaining batches of that flush instead of waiting a timeout for each.
- Query bindings are not recorded, only the SQL with its placeholders. SQL is cut at 10000 characters and exception messages at 5000, below the dashboard's limits.
- File paths are sent relative to the app's base path, so a zero-downtime deploy, which runs each release from a new directory, does not change them.
- A query's `location` is the first app frame that ran it. A query that only package code ran points at the first package frame outside `laravel/framework`.
- An exception's `location`, by which the dashboard groups it, is the line that threw it when that line is in the app, or else the first app frame that called into the vendor code that threw it. A view that failed to render is reported as the exception it failed on, located at the view.
- Queries on the connections in `ignore_connections` are skipped. The default is `fake`, the connection on which Statamic reports its flat-file (Stache) lookups as SQL while `app.debug` is on.
- A request handled by a catch-all route, a route that is nothing but one parameter matching any path such as Statamic's `/{segments?}`, is grouped by its path, so each page gets its own row. A route with a fixed part before such a parameter, such as Glide's `/img/{path}`, stays one group. A 404 on such a route stays grouped under the route, and a 404 that matched no route is grouped under `<404>`.
- Route parameters whose name contains `token`, `hash`, `signature`, `secret` or `password` are replaced by `{name}` in the recorded path.
- A request sends its `phases`, back to back from its start: `bootstrap` (only when the process booted for this request, so not under Octane), `middleware`, `controller`, `render` and `middleware` again on the way out. The controller starts in a marker middleware the agent appends last to the matched route, and ends when the router starts preparing its response. A request stopped by middleware, or one that matched no route, is all `middleware`. When the controller throws, the route pipeline renders the exception, so that time counts towards `controller`. After those come `sending` (from the handled response until the kernel starts terminating) and `terminating` (terminable middleware and the terminating callbacks, until the agent sends the trace from a callback it adds last). The request's `duration_ms` still ends when the response was handled, so sending and terminating lie after it. Not measured: terminating callbacks added while the app is already terminating, and Laravel's `whenRequestLifecycleIsLongerThan` handlers. A request also sends `action`, the controller action its route ran (`App\Http\Controllers\FlightController@index`, or `Closure`), null when no route matched.
- Outgoing requests are the calls the app makes with Laravel's HTTP client (`Http::`), recorded in the trace that made them with method, URL, host, status, duration and the app frame that made the call. Only scheme, host, port and path are sent: the query string and credentials in the URL stay in the app. A call that got no response (a failed connection) has no status. Guzzle used directly, without the HTTP client, is not recorded.
- A server error rendered from an exception Laravel does not report (`abort(500)` throws an `HttpException`) is still recorded, as unhandled, so it shows up under Issues, except while the app is down for maintenance. The dashboard gives a server error without any exception in its trace an issue of its own, per route and status, except a 503: maintenance mode answers with one during a deploy.
- An exception carries `handled`: `false` when it became the response of the request or made a worker job fail, `true` when the app caught and reported it itself inside a request or worker job, and `null` outside both (a command, a scheduled task), where the agent cannot tell.
- The line that threw and the first five app frames of a stack trace carry `source`: the line itself and the five lines around it (`start` is the first line's number). Only the app's own files are read, never vendor code. Set `TRACER_CAPTURE_SOURCE=false` to keep source code in the app.
- Cache reads, writes and forgets (Laravel's cache events) are timed per key. A request and a worker job send `cache` with every operation counted (`hits`, `misses`, `writes`, `ms` summed). Misses, writes, forgets and hits of 1 ms or more are also recorded as `cache` entries with store, key, operation and the app frame, at most 200 per trace; fast hits are only counted, and so is a forget of a key that was not there (Laravel reports it as failed, and Statamic forgets every asset's key on each page), so a Statamic page that reads hundreds of Stache keys stays small. Keys are sent as they are: set `TRACER_CAPTURE_CACHE=false` when they hold personal data.
- Durations start when the request reached the worker: under Octane at `RequestReceived`, otherwise at the newer of `LARAVEL_START` and `REQUEST_TIME_FLOAT`. Queries and jobs are placed at the moment they started.

## Upgrading

Deploy the dashboard before you upgrade the agent. A dashboard with this release drops request phases it does not know; older ones answer 422 to `sending` and `terminating` and store nothing of the batch. A dashboard drops payload keys it does not know (`phases`, `handled`, `source`, `cache`, `action`) and skips entries of a type it does not know, but dashboards from before that skip answer 422 to an unknown type and store nothing of the batch. This agent sends `outgoing_request` entries, so a dashboard older than the release that added them loses every batch that contains an outgoing call.

## Tests

```bash
cd packages/tracer-agent
composer install
vendor/bin/phpunit
```

The package has its own `vendor/` and no committed `composer.lock`, as is usual for a library.
