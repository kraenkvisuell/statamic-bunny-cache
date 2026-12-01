<?php

return [

    /*
    |--------------------------------------------------------------------------
    | bunny.net API
    |--------------------------------------------------------------------------
    |
    | The account API key (bunny.net dashboard → Account settings → API) and
    | the ID of the pull zone in front of this site. Several zones (e.g. one
    | per domain) can be given as a comma-separated list. Without both
    | values nothing is purged; pages are still marked cacheable.
    |
    */

    'api_key' => env('BUNNY_API_KEY'),

    'pull_zone_ids' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('BUNNY_PULL_ZONE_ID', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Edge cache lifetime
    |--------------------------------------------------------------------------
    |
    | How long (in seconds) bunny.net keeps a cached page. Statamic purges
    | pages whenever content changes, so this can be long. Browsers always
    | revalidate (max-age=0), so a purge reaches every visitor at once.
    |
    */

    'edge_ttl' => (int) env('BUNNY_CACHE_EDGE_TTL', 60 * 60 * 24 * 30),

    /*
    |--------------------------------------------------------------------------
    | Cache tag
    |--------------------------------------------------------------------------
    |
    | Every cached page is sent with this CDN-Tag header. Clearing the whole
    | static cache purges this tag only, so images, CSS and JS served
    | through the same pull zone stay cached.
    |
    */

    'tag' => env('BUNNY_CACHE_TAG', 'statamic-page'),

    /*
    |--------------------------------------------------------------------------
    | HTTP timeout
    |--------------------------------------------------------------------------
    */

    'timeout' => (int) env('BUNNY_CACHE_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Re-warming
    |--------------------------------------------------------------------------
    |
    | After purging pages by URL (an editor saved an entry), request each of
    | them again through the queue, so bunny.net has them before the next
    | visitor does. On by default unless the queue connection is `sync`.
    | The jobs go to Statamic's warm queue (static_caching.warm_queue and
    | warm_queue_connection) unless set here, `delay` seconds after the
    | purge. Purging all pages by tag warms the whole site (see `warm`).
    |
    */

    'rewarm' => [
        'enabled' => env('BUNNY_CACHE_REWARM'),
        'connection' => env('BUNNY_CACHE_REWARM_CONNECTION'),
        'queue' => env('BUNNY_CACHE_REWARM_QUEUE'),
        'delay' => (int) env('BUNNY_CACHE_REWARM_DELAY', 5),
        'timeout' => (int) env('BUNNY_CACHE_REWARM_TIMEOUT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Warming the whole site
    |--------------------------------------------------------------------------
    |
    | `php please bunny:warm` requests every page (with --queue: queues one
    | request per page on the rewarm queue), the pages most visitors land on
    | first. `order` lists them in tiers; every other page Statamic knows
    | follows. A URL is warmed once, in the first tier that lists it.
    |
    |   '/'                           a path, below every site's root
    |   '/blog/*'                     every known URL below the prefix
    |   'collection:pages'            a collection in tree (or sort) order
    |   'links:/'                     the links on that page, top to bottom
    |   'links:/ nav'                 … only those inside <nav>
    |   'links:/clients/*'            … on every matching page, in tier order
    |   '{entry:is_contact_page}'     the URL of every entry with that field set,
    |                                 also inside a rule: 'links:{entry:…}'
    |   App\Warm\Featured::class      an invokable class returning URLs or paths
    |
    | After all pages were purged by tag (a flush, `static:clear`), `delay`
    | seconds later the site is warmed this way through the queue, once per
    | burst. On by default unless the queue connection is `sync`.
    |
    */

    'warm' => [
        'order' => [],
        'after_flush' => env('BUNNY_CACHE_WARM_AFTER_FLUSH'),
        'delay' => (int) env('BUNNY_CACHE_WARM_DELAY', 15),
    ],

];
