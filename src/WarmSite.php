<?php

namespace Kraenkvisuell\StatamicBunnyCache;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;

/**
 * Warms the whole site after all pages were purged by tag (a flush, `static:clear`): runs
 * `bunny:warm --queue`, which queues one request per page in the configured order. Waits a
 * little (`bunny-cache.warm.delay`) and runs once for a burst of flushes: one job waits at a time.
 */
class WarmSite implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** The lock expires, so a job lost without running never blocks warming for good. */
    public int $uniqueFor = 3600;

    public function handle(): void
    {
        Artisan::call('statamic:bunny:warm', ['--queue' => true]);
    }
}
