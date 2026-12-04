# Tracer agent

A Laravel package that watches a monitored app and sends what it sees to a Tracer dashboard. It records four kinds of entries: requests, exceptions, database queries and queue jobs. Entries from one request or one job share a trace id.

## Install

The package is not on Packagist. Add it to the monitored app as a path repository (a local checkout of this repo) or a VCS repository.

```json
{
    "repositories": [
        { "type": "path", "url": "../tracer/packages/tracer-agent" }
    ]
}
```

For a VCS repository use `{ "type": "vcs", "url": "git@example.com:you/tracer.git" }` instead. Composer reads the package from the repository root, so a VCS install needs the package split into its own repository.

```bash
composer require jurnskie/tracer-agent:@dev
```

Laravel discovers the service provider on its own. Then set two variables in the app's `.env`:

```
TRACER_ENDPOINT=https://tracer.example.com/api/ingest
TRACER_TOKEN=<token printed by php artisan tracer:environment on the dashboard>
```

Optional settings:

- `TRACER_ENABLED=false` turns collection off.
- `TRACER_TIMEOUT=2` is the number of seconds to wait for the dashboard before a batch is dropped.

To change the defaults in a config file, run `php artisan vendor:publish --tag=tracer-agent-config`.

Do not install the agent in the dashboard itself. It would record its own ingest requests.

## Behaviour

- With `TRACER_ENABLED=false` or an empty `TRACER_TOKEN` the agent registers nothing.
- Entries are buffered in memory and sent at the end of the HTTP request or console command, and after each queue job. A batch holds at most 500 entries. Larger buffers go out as several requests.
- A job on a queue worker is its own trace, sent when the worker picks up the next job or stops. A sync job stays part of the request or command that dispatched it.
- Sending is best effort. If the dashboard is down, slow or answers with an error, the batch is dropped and the app carries on. The agent never retries.
- Query bindings are not recorded, only the SQL with its placeholders.

## Tests

```bash
cd packages/tracer-agent
composer install
vendor/bin/phpunit
```

The package has its own `vendor/` and no committed `composer.lock`, as is usual for a library.
