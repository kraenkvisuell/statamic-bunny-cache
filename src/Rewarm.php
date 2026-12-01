<?php

namespace Kraenkvisuell\StatamicBunnyCache;

/**
 * Queues warm requests after purges (see the `rewarm` and `warm` config): one WarmPage job per
 * page purged by URL, and after all pages were purged by tag one WarmSite job, which warms the
 * whole site in the configured order (`bunny:warm`). Wildcard purges are left out: Statamic
 * expands them to the URLs it knows, which are purged (and re-warmed) one by one.
 */
class Rewarm
{
    /**
     * @param  array<string, mixed>  $config  bunny-cache.rewarm
     * @param  array<string, mixed>  $warm  bunny-cache.warm
     */
    public function __construct(private readonly array $config, private readonly array $warm = []) {}

    public function enabled(): bool
    {
        return $this->switch($this->config['enabled'] ?? null);
    }

    /** Whether a purge of all pages queues WarmSite. */
    public function warmsAfterFlush(): bool
    {
        return $this->switch($this->warm['after_flush'] ?? null);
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

            WarmPage::dispatch($url, $this->timeout())
                ->onConnection($this->connection())
                ->onQueue($this->queue())
                ->delay((int) ($this->config['delay'] ?? 5));
        }
    }

    public function site(): void
    {
        if (! $this->warmsAfterFlush()) {
            return;
        }

        WarmSite::dispatch()
            ->onConnection($this->connection())
            ->onQueue($this->queue())
            ->delay((int) ($this->warm['delay'] ?? 15));
    }

    public function connection(): string
    {
        return (string) ($this->config['connection']
            ?? config('statamic.static_caching.warm_queue_connection')
            ?? config('queue.default'));
    }

    public function queue(): ?string
    {
        return $this->config['queue'] ?? config('statamic.static_caching.warm_queue');
    }

    public function timeout(): int
    {
        return (int) ($this->config['timeout'] ?? 60);
    }

    private function switch(mixed $value): bool
    {
        if ($value !== null && $value !== '') {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        // on by default, unless jobs run synchronously: then the warm requests would hold up the
        // save, and the delay that gives bunny.net time to finish the purge is ignored
        return config('queue.connections.'.$this->connection().'.driver') !== 'sync';
    }
}
