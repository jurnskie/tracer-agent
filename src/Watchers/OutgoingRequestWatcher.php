<?php

namespace Tracer\Agent\Watchers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tracer\Agent\HttpTransport;
use Tracer\Agent\Location;
use Tracer\Agent\Recorder;

/**
 * Requests the app makes with Laravel's HTTP client. Only scheme, host, port and path are sent: the query string
 * and credentials in the URL stay in the app. A request that never got a response has no status.
 */
class OutgoingRequestWatcher implements Watcher
{
    /** Below the dashboard's 2048 character limit. */
    private const MAX_URL = 2000;

    /** The most requests kept in flight; one that never got an answer or a failure event must not pile up. */
    private const MAX_IN_FLIGHT = 100;

    /**
     * When each request in flight was sent, oldest first, by method and URL: a failed connection arrives with a
     * new Request object, so the object itself cannot be the key.
     *
     * @var array<string, list<float>>
     */
    private array $sent = [];

    public function __construct(
        private readonly Recorder $recorder,
        private readonly Location $location,
    ) {}

    public function register(Dispatcher $events): void
    {
        $events->listen(RequestSending::class, function (RequestSending $event) {
            if (count($this->sent) >= self::MAX_IN_FLIGHT) {
                $this->sent = [];
            }
            $this->sent[$this->key($event->request)][] = microtime(true);
        });
        $events->listen(ResponseReceived::class, fn (ResponseReceived $event) => $this->record($event->request, $event->response->status()));
        $events->listen(ConnectionFailed::class, fn (ConnectionFailed $event) => $this->record($event->request, null));
    }

    private function record(Request $request, ?int $status): void
    {
        $key = $this->key($request);
        $sentAt = isset($this->sent[$key]) ? array_shift($this->sent[$key]) : null;
        if (($this->sent[$key] ?? []) === []) {
            unset($this->sent[$key]);
        }

        if ($sentAt === null || $request->hasHeader(HttpTransport::HEADER)) {
            return;
        }

        $uri = $request->toPsrRequest()->getUri();
        $port = $uri->getPort() === null ? '' : ':'.$uri->getPort();

        $this->recorder->record(
            'outgoing_request',
            [
                'method' => $request->method(),
                'url' => Str::limit($uri->getScheme().'://'.$uri->getHost().$port.$uri->getPath(), self::MAX_URL, ''),
                'host' => $uri->getHost(),
                'status' => $status,
                'location' => $this->location->inTrace(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 40)),
            ],
            (microtime(true) - $sentAt) * 1000,
            Carbon::createFromTimestamp($sentAt, 'UTC'),
        );
    }

    private function key(Request $request): string
    {
        return $request->method().' '.$request->url();
    }
}
