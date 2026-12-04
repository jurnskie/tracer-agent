<?php

namespace Tracer\Agent;

use Illuminate\Support\Facades\Http;
use Throwable;

class HttpTransport implements Transport
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $token,
        private readonly float $timeout,
    ) {}

    public function send(array $entries): void
    {
        try {
            Http::withToken($this->token)
                ->acceptJson()
                ->timeout($this->timeout)
                ->connectTimeout($this->timeout)
                ->post($this->endpoint, ['entries' => $entries]);
        } catch (Throwable) {
            // The agent must never break the monitored app: drop the batch.
        }
    }
}
