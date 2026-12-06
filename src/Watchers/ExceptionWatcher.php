<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\ResponseTrait;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Routing\Events\Routing;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Throwable;
use Tracer\Agent\Location;
use Tracer\Agent\Recorder;
use Tracer\Agent\Source;
use WeakMap;

/**
 * Reported exceptions, and an unreported one a request's server error was rendered from, with whether the app handled them. Unhandled is the exception a request's response was
 * rendered from, or the one that made a worker job fail; any other exception reported inside a request or a
 * worker job was caught and reported by the app itself. Outside both, it is not known: handled is null.
 */
class ExceptionWatcher implements Watcher
{
    private const MAX_FRAMES = 20;

    /** App frames, after the throw site, that carry their source lines. */
    private const FRAMES_WITH_SOURCE = 5;

    /** Below the dashboard's 10000 character limit. */
    private const MAX_MESSAGE = 5000;

    /** Wrappers a view adds around the exception it failed on; the class and message come from the cause. */
    private const VIEW_WRAPPERS = [
        ViewException::class,
        'Spatie\LaravelIgnition\Exceptions\ViewException',
    ];

    /** Whether a request or a worker job is running: only then is it known what handled means. */
    private bool $inRequest = false;

    private bool $inWorkerJob = false;

    /** @var WeakMap<Throwable, string> the recorder key of each recorded exception, to amend once it turns out unhandled */
    private WeakMap $recorded;

    /** @var WeakMap<Throwable, true> exceptions known to be unhandled before they were reported */
    private WeakMap $unhandled;

    public function __construct(
        private readonly Recorder $recorder,
        private readonly Location $location,
    ) {
        $this->recorded = new WeakMap;
        $this->unhandled = new WeakMap;
    }

    public function register(Dispatcher $events): void
    {
        $events->listen(MessageLogged::class, $this->handle(...));

        // Block closures: a listener that returns false stops the event for every listener after it.
        $events->listen(Routing::class, function () {
            $this->inRequest = true;
        });
        $events->listen(RequestHandled::class, function (RequestHandled $event) {
            // Laravel's own responses remember the exception they were rendered from; a streamed or file response does not.
            $exception = in_array(ResponseTrait::class, class_uses_recursive($event->response), true) ? $event->response->exception : null;
            if ($exception instanceof Throwable) {
                $this->markUnhandled($exception);
                // Laravel does not report some exceptions (abort(500) throws an HttpException): a server error
                // rendered from one is still recorded, so it shows up as an issue. Not while the app is down for
                // maintenance: its 503s during a deploy are no fault.
                if ($event->response->getStatusCode() >= 500 && ! isset($this->recorded[$exception]) && ! app()->isDownForMaintenance()) {
                    $this->record($exception);
                }
            }
            $this->inRequest = false;
        });

        $events->listen(JobProcessing::class, function (JobProcessing $event) {
            if (! $event->job instanceof SyncJob) {
                $this->inWorkerJob = true;
            }
        });
        // A sync job's exception goes on to the request, which decides whether it was handled.
        $events->listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event) {
            if (! $event->job instanceof SyncJob) {
                $this->markUnhandled($event->exception);
            }
        });
        // The worker reports a failed job's exception after JobFailed: the job ends at the next loop.
        $events->listen(Looping::class, function () {
            $this->inWorkerJob = false;
        });
    }

    private function markUnhandled(Throwable $exception): void
    {
        $this->unhandled[$exception] = true;

        if (isset($this->recorded[$exception])) {
            $this->recorder->amend($this->recorded[$exception], ['handled' => false]);
        }
    }

    public function handle(MessageLogged $event): void
    {
        $exception = $event->context['exception'] ?? null;

        if ($exception instanceof Throwable) {
            $this->record($exception);
        }
    }

    private function record(Throwable $exception): void
    {
        $cause = $this->unwrapView($exception);
        $withSource = (bool) config('tracer-agent.capture_source', true);
        $source = $withSource && $this->location->isApp($cause->getFile()) ? Source::around($cause->getFile(), $cause->getLine()) : null;

        $key = $this->recorder->record(
            'exception',
            array_filter([
                'class' => $cause::class,
                'message' => Str::limit($cause->getMessage() ?: $cause::class, self::MAX_MESSAGE),
                'code' => (string) $cause->getCode(),
                'file' => $this->location->relative($cause->getFile()),
                'line' => $cause->getLine(),
                'location' => $this->location->forException($exception),
                'trace' => $this->frames($cause, $withSource),
                'handled' => $this->handled($exception),
                'source' => $source,
            ], fn ($value, string $key) => $key === 'handled' || $value !== null, ARRAY_FILTER_USE_BOTH),
            null,
        );

        if ($key !== null) {
            $this->recorded[$exception] = $key;
        }
    }

    private function handled(Throwable $exception): ?bool
    {
        if (isset($this->unhandled[$exception])) {
            return false;
        }

        return $this->inRequest || $this->inWorkerJob ? true : null;
    }

    private function unwrapView(Throwable $exception): Throwable
    {
        while ($this->isViewWrapper($exception) && $exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }

    private function isViewWrapper(Throwable $exception): bool
    {
        foreach (self::VIEW_WRAPPERS as $wrapper) {
            if ($exception instanceof $wrapper) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first frames, the first few app frames among them with the lines around their call.
     *
     * @return list<array<string, mixed>>
     */
    private function frames(Throwable $exception, bool $withSource): array
    {
        $sourced = 0;

        return array_map(function (array $frame) use ($withSource, &$sourced) {
            $file = $frame['file'] ?? null;
            $source = null;
            if ($withSource && is_string($file) && isset($frame['line']) && $sourced < self::FRAMES_WITH_SOURCE && $this->location->isApp($file)) {
                $source = Source::around($file, (int) $frame['line']);
                $sourced += $source === null ? 0 : 1;
            }

            return array_filter([
                'file' => is_string($file) ? $this->location->relative($file) : null,
                'line' => $frame['line'] ?? null,
                'function' => $frame['function'] ?? null,
                'class' => $frame['class'] ?? null,
                'source' => $source,
            ], fn ($value) => $value !== null);
        }, array_slice($exception->getTrace(), 0, self::MAX_FRAMES));
    }
}
