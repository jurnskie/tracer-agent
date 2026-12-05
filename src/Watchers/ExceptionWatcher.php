<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Throwable;
use Tracer\Agent\Location;
use Tracer\Agent\Recorder;

class ExceptionWatcher implements Watcher
{
    private const MAX_FRAMES = 20;

    /** Below the dashboard's 10000 character limit. */
    private const MAX_MESSAGE = 5000;

    /** Wrappers a view adds around the exception it failed on; the class and message come from the cause. */
    private const VIEW_WRAPPERS = [
        ViewException::class,
        'Spatie\LaravelIgnition\Exceptions\ViewException',
    ];

    public function __construct(
        private readonly Recorder $recorder,
        private readonly Location $location,
    ) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(MessageLogged::class, $this->handle(...));
    }

    public function handle(MessageLogged $event): void
    {
        $exception = $event->context['exception'] ?? null;

        if (! $exception instanceof Throwable) {
            return;
        }

        $cause = $this->unwrapView($exception);

        $this->recorder->record(
            'exception',
            [
                'class' => $cause::class,
                'message' => Str::limit($cause->getMessage() ?: $cause::class, self::MAX_MESSAGE),
                'code' => (string) $cause->getCode(),
                'file' => $this->location->relative($cause->getFile()),
                'line' => $cause->getLine(),
                'location' => $this->location->forException($exception),
                'trace' => $this->frames($cause),
            ],
            null,
        );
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

    /** @return list<array<string, mixed>> */
    private function frames(Throwable $exception): array
    {
        return array_map(
            fn (array $frame) => array_filter([
                'file' => isset($frame['file']) ? $this->location->relative($frame['file']) : null,
                'line' => $frame['line'] ?? null,
                'function' => $frame['function'] ?? null,
                'class' => $frame['class'] ?? null,
            ], fn ($value) => $value !== null),
            array_slice($exception->getTrace(), 0, self::MAX_FRAMES),
        );
    }
}
