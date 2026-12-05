<?php

namespace Tracer\Agent;

interface Transport
{
    /**
     * Send one batch of at most 500 entries. Never throws.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return bool false when the dashboard could not be reached (connection error or timeout), so the
     *              caller stops instead of waiting a timeout per remaining batch
     */
    public function send(array $entries): bool;
}
