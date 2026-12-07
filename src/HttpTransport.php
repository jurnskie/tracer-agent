<?php

namespace Tracer\Agent;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

class HttpTransport implements ChecksSettings, Transport
{
    /** Marks the agent's own ingest requests, so an app that also runs the agent does not record them. */
    public const HEADER = 'X-Tracer-Agent';

    /** Which version of the panel's settings the agent runs with, so the panel can show whether a change arrived. */
    public const SETTINGS_HEADER = 'X-Tracer-Settings';

    public function __construct(
        private readonly string $endpoint,
        private readonly string $token,
        private readonly float $timeout,
        private readonly ?RemoteSettings $settings = null,
    ) {}

    public function send(array $entries): bool
    {
        try {
            $response = $this->request()->post($this->endpoint, ['entries' => $entries]);

            if ($response->successful()) {
                $this->settings?->received($response->json('settings'));
            }

            return true;
        } catch (Throwable) {
            // The agent must never break the monitored app: drop the batch.
            return false;
        }
    }

    /** GET on the ingest endpoint answers the settings alone. */
    public function checkSettings(): void
    {
        if ($this->settings === null || ! $this->settings->checkDue()) {
            return;
        }

        try {
            $response = $this->request()->get($this->endpoint);

            if ($response->successful()) {
                $this->settings->received($response->json('settings'));
            }
        } catch (Throwable) {
            // The agent must never break the monitored app: try again at the next check.
            return;
        }
    }

    private function request(): PendingRequest
    {
        return Http::withToken($this->token)
            ->withHeaders(array_filter([self::HEADER => '1', self::SETTINGS_HEADER => $this->settings?->version()], fn (?string $value) => $value !== null))
            ->acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout($this->timeout);
    }
}
