<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\Events\MessageLogged;
use Throwable;
use Tracer\Agent\Recorder;

class ExceptionWatcher implements Watcher
{
    private const MAX_FRAMES = 20;

    public function __construct(private readonly Recorder $recorder) {}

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

        $this->recorder->record(
            'exception',
            [
                'class' => $exception::class,
                'message' => $exception->getMessage() ?: $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => $this->frames($exception),
            ],
            null,
        );
    }

    /** @return list<array<string, mixed>> */
    private function frames(Throwable $exception): array
    {
        return array_map(
            fn (array $frame) => array_filter([
                'file' => $frame['file'] ?? null,
                'line' => $frame['line'] ?? null,
                'function' => $frame['function'] ?? null,
                'class' => $frame['class'] ?? null,
            ], fn ($value) => $value !== null),
            array_slice($exception->getTrace(), 0, self::MAX_FRAMES),
        );
    }
}
