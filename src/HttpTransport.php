<?php

namespace Tracer\Agent;

use Illuminate\Support\Facades\Http;
use Throwable;

class HttpTransport implements Transport
{
    /** Marks the agent's own ingest requests, so an app that also runs the agent does not record them. */
    public const HEADER = 'X-Tracer-Agent';

    public function __construct(
        private readonly string $endpoint,
        private readonly string $token,
        private readonly float $timeout,
    ) {}

    public function send(array $entries): bool
    {
        try {
            Http::withToken($this->token)
                ->withHeaders([self::HEADER => '1'])
                ->acceptJson()
                ->timeout($this->timeout)
                ->connectTimeout($this->timeout)
                ->post($this->endpoint, ['entries' => $entries]);

            return true;
        } catch (Throwable) {
            // The agent must never break the monitored app: drop the batch.
            return false;
        }
    }
}
