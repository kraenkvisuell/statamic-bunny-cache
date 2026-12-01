<?php

namespace Kraenkvisuell\StatamicBunnyCache\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Kraenkvisuell\StatamicBunnyCache\Rewarm;
use Kraenkvisuell\StatamicBunnyCache\Warm\WarmOrder;
use Kraenkvisuell\StatamicBunnyCache\WarmPage;
use Statamic\Console\RunsInPlease;
use Throwable;

class WarmCommand extends Command
{
    use RunsInPlease;

    protected $signature = 'statamic:bunny:warm
        {--queue : Queue one request per page, in this order}
        {--dry-run : Only list the pages, in their tiers}
        {--insecure : Skip SSL verification}';

    protected $description = 'Warm the cached pages at bunny.net in the order of bunny-cache.warm.order, then every other page';

    public function handle(Rewarm $rewarm): int
    {
        $verify = ! $this->option('insecure') && ! config('statamic.static_caching.warm_insecure', false);
        $timeout = $rewarm->timeout();
        $order = new WarmOrder((array) config('bunny-cache.warm.order', []), $verify, $timeout);

        $tiers = $order->tiers();

        foreach ($order->warnings() as $warning) {
            $this->components->warn($warning);
        }

        foreach ($tiers as $rule => $urls) {
            $this->line(sprintf('<info>%s</info>: %d URLs', $rule, count($urls)));

            if ($this->option('dry-run') || $this->output->isVerbose()) {
                foreach ($urls as $url) {
                    $this->line("  {$url}");
                }
            }
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $urls = array_merge(...array_values($tiers));

        if ($this->option('queue')) {
            foreach ($urls as $url) {
                WarmPage::dispatch($url, $timeout, $verify)
                    ->onConnection($rewarm->connection())
                    ->onQueue($rewarm->queue());
            }

            $this->components->info('Queued '.count($urls).' warm requests.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($urls as $url) {
            try {
                $status = Http::timeout($timeout)
                    ->withOptions(['verify' => $verify])
                    ->withHeaders(['User-Agent' => 'statamic-bunny-cache warmer'])
                    ->get($url)
                    ->status();
            } catch (Throwable $e) {
                $status = $e->getMessage();
            }

            $ok = is_int($status) && $status < 400;
            $failed += $ok ? 0 : 1;
            $this->components->twoColumnDetail($url, $ok ? "<info>{$status}</info>" : "<error>{$status}</error>");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
