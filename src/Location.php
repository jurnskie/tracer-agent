<?php

declare(strict_types=1);

namespace Tracer\Agent;

use Illuminate\View\ViewException;
use Throwable;

/**
 * Where in the monitored app something happened, as a path relative to the app's base path. Absolute paths change
 * with every release directory a zero-downtime deploy creates, so they never go into an entry.
 */
final class Location
{
    private readonly string $base;

    private readonly string $vendor;

    private readonly string $framework;

    private readonly string $artisan;

    private readonly string $index;

    private readonly string $own;

    public function __construct(string $basePath, string $publicPath, ?string $vendorPath = null, ?string $ownPath = null)
    {
        $this->base = rtrim($basePath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $this->vendor = rtrim($vendorPath ?? $this->base.'vendor', DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $this->framework = $this->vendor.'laravel'.DIRECTORY_SEPARATOR.'framework'.DIRECTORY_SEPARATOR;
        $this->artisan = $this->base.'artisan';
        $this->index = rtrim($publicPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.php';
        $this->own = rtrim($ownPath ?? __DIR__, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
    }

    /**
     * The first application frame of a trace as path:line. Without one, the first vendor frame outside the
     * framework and this agent, so a query a package runs still points at that package.
     *
     * @param  array<int, array<string, mixed>>  $trace
     */
    public function inTrace(array $trace): ?string
    {
        $fallback = null;

        foreach ($trace as $frame) {
            $file = $frame['file'] ?? null;

            if (! is_string($file) || $this->isInternal($file)) {
                continue;
            }

            if (! $this->isVendor($file)) {
                return $this->at($file, $frame['line'] ?? null);
            }

            $fallback ??= $this->at($file, $frame['line'] ?? null);
        }

        return $fallback;
    }

    /**
     * Where an exception belongs: the view that failed to render, the line that threw it when that line is in
     * the app, or else the first application frame that led to it. An exception thrown inside vendor code is
     * grouped by the app code that called it, not by the vendor line every caller shares.
     */
    public function forException(Throwable $exception): string
    {
        if ($exception instanceof ViewException && preg_match('/\(View: (?P<path>.*?)\)$/', $exception->getMessage(), $matches)) {
            return $this->relative($matches['path']);
        }

        if (! $this->isVendor($exception->getFile())) {
            return $this->at($exception->getFile(), $exception->getLine());
        }

        foreach ($exception->getTrace() as $frame) {
            $file = $frame['file'] ?? null;

            if (is_string($file) && ! $this->isVendor($file) && ! str_starts_with($file, $this->own)) {
                return $this->at($file, $frame['line'] ?? null);
            }
        }

        return $this->at($exception->getFile(), $exception->getLine());
    }

    /** A file of the app itself: not vendor code, the framework, this agent or the entry scripts. */
    public function isApp(string $file): bool
    {
        return ! $this->isVendor($file) && ! $this->isInternal($file);
    }

    public function relative(string $file): string
    {
        return str_starts_with($file, $this->base) ? substr($file, strlen($this->base)) : $file;
    }

    private function at(string $file, mixed $line): string
    {
        return $this->relative($file).':'.(is_int($line) ? $line : 0);
    }

    private function isVendor(string $file): bool
    {
        return str_starts_with($file, $this->vendor) || $file === $this->artisan || $file === $this->index;
    }

    private function isInternal(string $file): bool
    {
        return str_starts_with($file, $this->framework) || str_starts_with($file, $this->own) || $file === $this->artisan || $file === $this->index;
    }
}
