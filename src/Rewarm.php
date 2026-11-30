<?php

namespace Kraenkvisuell\StatamicBunnyCache;

/**
 * Queues a warm request for every page purged by URL (see the `rewarm` config). Wildcard
 * purges are left out: Statamic expands them to the URLs it knows, which are purged (and
 * re-warmed) one by one. Purging all pages by tag warms nothing; that's what `static:warm`
 * (or the site's own warm command) is for.
 */
class Rewarm
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config) {}

    public function enabled(): bool
    {
        $enabled = $this->config['enabled'] ?? null;

        if ($enabled !== null && $enabled !== '') {
            return filter_var($enabled, FILTER_VALIDATE_BOOL);
        }

        // on by default, unless jobs run synchronously: then the warm requests would hold up the
        // save, and the delay that gives bunny.net time to finish the purge is ignored
        return config('queue.connections.'.$this->connection().'.driver') !== 'sync';
    }

    /**
     * @param  array<int, string>  $urls
     */
    public function urls(array $urls): void
    {
        if (! $this->enabled()) {
            return;
        }

        foreach (array_unique($urls) as $url) {
            if (str_contains($url, '*')) {
                continue;
            }

            WarmPage::dispatch($url, (int) ($this->config['timeout'] ?? 60))
                ->onConnection($this->connection())
                ->onQueue($this->config['queue'] ?? config('statamic.static_caching.warm_queue'))
                ->delay((int) ($this->config['delay'] ?? 5));
        }
    }

    private function connection(): string
    {
        return (string) ($this->config['connection']
            ?? config('statamic.static_caching.warm_queue_connection')
            ?? config('queue.default'));
    }
}
