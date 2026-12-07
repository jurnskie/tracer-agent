<?php

namespace Tracer\Agent;

/** A transport that can ask the dashboard for the panel's settings without sending entries. */
interface ChecksSettings
{
    /** Fetch and apply the settings when a check is due. Never throws. */
    public function checkSettings(): void;
}
