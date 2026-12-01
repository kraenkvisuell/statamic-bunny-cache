<?php

namespace Kraenkvisuell\StatamicBunnyCache;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Requests a purged page through the pull zone, so bunny.net holds it again before a visitor
 * asks for it. A server error (bunny.net gives up on a slow first render with a 504) is tried
 * again a minute later. One waiting job per URL: a purge while one waits doesn't add another,
 * and once a job runs, the next purge queues a new one.
 */
class WarmPage implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** The lock expires, so a job lost without running never blocks the URL for good. */
    public int $uniqueFor = 3600;

    public function __construct(public string $url, public int $requestTimeout = 60, public bool $verify = true) {}

    public function uniqueId(): string
    {
        return $this->url;
    }

    public function handle(): void
    {
        $response = Http::timeout($this->requestTimeout)
            ->withOptions(['verify' => $this->verify])
            ->withHeaders(['User-Agent' => 'statamic-bunny-cache warmer'])
            ->get($this->url);

        if ($response->serverError()) {
            throw new RuntimeException("Warming {$this->url} failed with status {$response->status()}.");
        }
    }
}
