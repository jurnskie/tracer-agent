<?php

namespace Tracer\Agent;

interface Transport
{
    /**
     * Send one batch of at most 500 entries. Never throws.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    public function send(array $entries): void;
}
