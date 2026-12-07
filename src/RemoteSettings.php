<?php

namespace Tracer\Agent;

use Illuminate\Contracts\Config\Repository;
use Throwable;

/**
 * The settings chosen for this environment in the Tracer panel. Every ingest response carries them; they are kept in
 * a file, so a new request starts with them, and laid over this app's tracer-agent config. A setting the panel left
 * empty is not in them, so the app's own config (or .env) still decides it.
 *
 * Sampling and source capture follow from the next trace. Turning cache capture on or off takes the next request,
 * or a restart for a queue worker, since the cache watcher is registered when the app boots.
 */
class RemoteSettings
{
    /** The tracer-agent config key each setting is laid over. */
    private const KEYS = [
        'sample_rate' => 'sample_rate',
        'keep_slower_than_ms' => 'keep_slower_than_ms',
        'capture_cache' => 'capture_cache',
        'capture_source' => 'capture_source',
    ];

    /** How long a check for new settings counts, across all of the app's processes. */
    public const CHECK_SECONDS = 60;

    private ?string $version = null;

    /** @var array<string, mixed>|null the app's own values, before any settings were laid over them */
    private ?array $base = null;

    public function __construct(private readonly Repository $config, private readonly string $path) {}

    /** Lay the settings last received over the config, before the watchers read it. */
    public function applyStored(): void
    {
        try {
            $stored = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;
        } catch (Throwable) {
            return;
        }

        if (is_array($stored)) {
            $this->apply($stored);
        }
    }

    /**
     * Whether it is time to ask the dashboard for the settings, claiming the check when it is. The time of the last
     * check is a file's, so PHP-FPM workers share it: an app asks at most about once a minute, not once per worker.
     */
    public function checkDue(): bool
    {
        $marker = $this->path.'.checked';
        clearstatcache(true, $marker);
        $checked = @filemtime($marker);

        if ($checked !== false && time() - $checked < self::CHECK_SECONDS) {
            return false;
        }

        $directory = dirname($marker);
        if (! is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }

        return @touch($marker);
    }

    /** The version of the settings in use, null before any arrived. */
    public function version(): ?string
    {
        return $this->version;
    }

    /**
     * Take the settings an ingest response carried: applied at once and kept for the next request when they changed.
     */
    public function received(mixed $settings): void
    {
        if (! is_array($settings) || ! is_string($settings['version'] ?? null) || $settings['version'] === $this->version) {
            return;
        }

        $this->apply($settings);

        try {
            $directory = dirname($this->path);
            if (! is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }
            // Written aside and moved in place, so a request starting meanwhile never reads half a file.
            $temporary = $this->path.'.'.getmypid().'.tmp';
            if (file_put_contents($temporary, json_encode($settings)) !== false) {
                rename($temporary, $this->path);
            }
        } catch (Throwable) {
            // The agent must never break the app: the settings still hold for this process.
            return;
        }
    }

    /** @param  array<string, mixed>  $settings */
    private function apply(array $settings): void
    {
        // A setting cleared in the panel falls back to the app's own value, also in a long-running worker.
        $this->base ??= array_map(fn (string $key) => $this->config->get("tracer-agent.$key"), [...self::KEYS, 'sample_routes' => 'sample_routes']);

        foreach (self::KEYS as $setting => $key) {
            $this->config->set("tracer-agent.$key", array_key_exists($setting, $settings) ? $settings[$setting] : $this->base[$setting]);
        }

        $routes = [];
        foreach (is_array($settings['routes'] ?? null) ? $settings['routes'] : [] as $route) {
            if (is_array($route) && is_string($route['route'] ?? null) && is_numeric($route['rate'] ?? null)) {
                $routes[$route['route']] = (float) $route['rate'];
            }
        }
        $this->config->set('tracer-agent.sample_routes', [...(array) ($this->base['sample_routes'] ?? []), ...$routes]);

        $this->version = is_string($settings['version'] ?? null) ? $settings['version'] : null;
    }
}
