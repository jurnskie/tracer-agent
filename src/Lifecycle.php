<?php

namespace Tracer\Agent;

/**
 * When the current request passed each point of Laravel's lifecycle, as microtime(true), turned into the
 * phases of the request: bootstrap, middleware, controller, render and middleware again on the way out, then,
 * once the response is handled, sending it and terminating. Only points that were passed become phases, so a
 * request stopped by middleware is all middleware.
 */
class Lifecycle
{
    private ?float $booted = null;

    private ?float $controllerStarted = null;

    private ?float $controllerEnded = null;

    private ?float $rendered = null;

    private ?float $terminatingStarted = null;

    public function booted(?float $at = null): void
    {
        $this->booted = $at ?? microtime(true);
    }

    /** A new request in a long-lived worker: what the previous one passed is not this one's. */
    public function reset(): void
    {
        $this->controllerStarted = $this->controllerEnded = $this->rendered = $this->terminatingStarted = null;
    }

    /** Called by MarkController, the innermost route middleware, right before the controller runs. */
    public function controllerStarting(?float $at = null): void
    {
        $this->controllerStarted = $at ?? microtime(true);
        $this->controllerEnded = $this->rendered = null;
    }

    /** The router turns what the controller returned into a response: the first time after the controller ran. */
    public function preparingResponse(?float $at = null): void
    {
        if ($this->controllerStarted !== null && $this->controllerEnded === null) {
            $this->controllerEnded = $at ?? microtime(true);
        }
    }

    public function responsePrepared(?float $at = null): void
    {
        if ($this->controllerEnded !== null && $this->rendered === null) {
            $this->rendered = $at ?? microtime(true);
        }
    }

    /** The kernel starts terminating: the response has been sent. */
    public function terminating(?float $at = null): void
    {
        $this->terminatingStarted = $at ?? microtime(true);
    }

    /**
     * The phases after the request was handled, in milliseconds from its start: sending the response, until the
     * kernel starts terminating, and terminating (terminable middleware and terminating callbacks) until $end.
     * Empty when the kernel did not terminate after the request was handled.
     *
     * @return list<array{name: string, offset_ms: float, duration_ms: float}>
     */
    public function afterResponse(float $start, float $handled, float $end): array
    {
        $terminating = $this->terminatingStarted;
        if ($terminating === null || $terminating < $handled || $terminating > $end) {
            return [];
        }

        return [
            $this->phase('sending', $start, $handled, $terminating),
            $this->phase('terminating', $start, $terminating, $end),
        ];
    }

    /** @return array{name: string, offset_ms: float, duration_ms: float} */
    private function phase(string $name, float $start, float $from, float $to): array
    {
        return [
            'name' => $name,
            'offset_ms' => round(($from - $start) * 1000, 3),
            'duration_ms' => round(($to - $from) * 1000, 3),
        ];
    }

    /**
     * The phases between the request's start and its end, back to back, in milliseconds from the start.
     *
     * @return list<array{name: string, offset_ms: float, duration_ms: float}>
     */
    public function phases(float $start, float $end): array
    {
        $within = fn (?float $at) => $at !== null && $at > $start && $at <= $end;
        $marks = [];

        // A worker booted before the request (Octane, a test) has no bootstrap of its own.
        if ($within($this->booted)) {
            $marks[] = ['bootstrap', $this->booted];
        }

        if ($within($this->controllerStarted)) {
            $marks[] = ['middleware', $this->controllerStarted];
            if ($within($this->controllerEnded)) {
                $marks[] = ['controller', $this->controllerEnded];
                if ($within($this->rendered)) {
                    $marks[] = ['render', $this->rendered];
                    $marks[] = ['middleware', $end];
                } else {
                    $marks[] = ['render', $end];
                }
            } else {
                // No response was prepared after the controller: it lasts until the request was handled.
                $marks[] = ['controller', $end];
            }
        } else {
            $marks[] = ['middleware', $end];
        }

        $phases = [];
        $cursor = $start;
        foreach ($marks as [$name, $at]) {
            $phases[] = $this->phase($name, $start, $cursor, $at);
            $cursor = $at;
        }

        return $phases;
    }
}
