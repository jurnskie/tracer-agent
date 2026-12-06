<?php

namespace Tracer\Agent;

use SplFileObject;
use Throwable;

/** The lines of source around a line of the app, so a stack trace can be read without the code at hand. */
final class Source
{
    /** Lines shown before and after the line itself. */
    public const RADIUS = 5;

    /** Below the dashboard's 1000 character limit: a minified line says nothing anyway. */
    private const MAX_LINE = 500;

    /** Bigger files are generated, not written: their source is not worth sending. */
    private const MAX_FILE_BYTES = 2_000_000;

    /** @return array{start: int, lines: list<string>}|null */
    public static function around(string $file, int $line): ?array
    {
        if ($line < 1 || ! is_file($file) || ! is_readable($file) || filesize($file) > self::MAX_FILE_BYTES) {
            return null;
        }

        try {
            $handle = new SplFileObject($file);
            $start = max($line - self::RADIUS, 1);
            $handle->seek($start - 1);

            $lines = [];
            while (! $handle->eof() && count($lines) < self::RADIUS * 2 + 1) {
                $lines[] = mb_strimwidth(rtrim((string) $handle->current(), "\r\n"), 0, self::MAX_LINE, '…');
                $handle->next();
            }
        } catch (Throwable) {
            return null;
        }

        return $lines === [] ? null : ['start' => $start, 'lines' => $lines];
    }
}
