# CLAUDE.md

Statamic addon `kraenkvisuell/statamic-bunny-cache` (namespace `Kraenkvisuell\StatamicBunnyCache`): a static caching strategy `bunny` that makes the bunny.net pull zone in front of a Statamic 6 site the full measure cache, and purges it through the bunny.net API when Statamic invalidates pages. See README.md for what users see.

## Commands

- `composer test`: PHPStan (level 6, `src`), Pint check, Pest
- `vendor/bin/pest --filter="purges a wildcard"`: single test
- `composer lint`: fix formatting

Pest is `^4.0||^5.0` on purpose: Pest 5 needs PHP 8.4 and Symfony 8 (Laravel 12 is on Symfony 7), so PHP 8.3 and Laravel 12 run on Pest 4 (PHPUnit 12) and the rest on Pest 5 (PHPUnit 13). Tests must work on both. `composer.lock` is not committed.

## Architecture

- `ServiceProvider` registers the `bunny` driver on `StaticCacheManager` (and the strategy config if missing), the `BunnyApi` singleton, the scoped `PendingPurge` and `EdgeCacheableResponse`, the two `please` commands, and a `RequestHandled` listener.
- `BunnyCacher` extends `FileCacher` on purpose: Statamic's `NoCacheReplacer`, `CsrfTokenReplacer` and `ScriptController` only output the placeholder + JS page for `instanceof FileCacher`. It never touches files: `hasCachedPage()` is always false, `cachePage()` records the URL and marks the response with the to-be-cached content, invalidation queues purges. Re-check these `instanceof FileCacher` places in `vendor/statamic/cms/src/StaticCaching` when Statamic changes static caching.
- `EdgeCacheableResponse` (on `RequestHandled`, after all middleware) strips cookies and sets `Cache-Control: public, max-age=0, s-maxage` + `CDN-Tag` on marked 200 GET/HEAD responses only, and replaces their content with the to-be-cached version. Statamic < 6.3.2 (statamic/cms#13953) left the first visitor's nocache regions and CSRF token in the response it sent; the addon supports `^6.0`, so this replacement is what keeps those versions safe. CI runs every PHP/Laravel combination on Statamic `6.0.0` (Laravel 12 only, with `audit.block-insecure` off, since Composer blocks releases with security advisories) and on the latest stable release.
- `PendingPurge` collects URLs / "everything" and runs once via a named `defer()` (`always: true`): after the HTTP response, after an artisan/please command, after a queued job. Apps with a Laravel 10 `app/Http/Kernel.php` lack the `InvokeDeferredCallbacks` middleware, so a `terminating()` callback runs it as a fallback (a second `run()` finds nothing). "Everything" purges by `CDN-Tag`, not the whole zone, so assets stay cached.
- `Rewarm` (bound per call from `bunny-cache.rewarm` and `bunny-cache.warm`) queues a `WarmPage` job per URL that `PendingPurge` purged by URL, and one `WarmSite` (delayed, unique until processing) after a tag purge; after a successful purge only. On by default unless the connection's driver is `sync`; Statamic's `warm_queue` / `warm_queue_connection` unless configured. `WarmPage` is `ShouldBeUniqueUntilProcessing` per URL with an expiring lock (`uniqueFor`), throws on 5xx so the queue retries.
- `WarmSite` runs `bunny:warm --queue` (`Console\WarmCommand`), which takes its URLs from `Warm\WarmOrder`: tiers resolved from `bunny-cache.warm.order` (paths, `*` prefixes, `collection:`, `links:` read over HTTP with DOMXPath, `{entry:field}` placeholders, invokable classes), then every other known URL. Known URLs are published entries plus Statamic's `WarmableUrls::all()` where that class exists (not in 6.0.0), so links outside the site never get in. URLs are normalized without a trailing slash, like `absoluteUrl()`.
- Tests: Statamic `AddonTestCase` + testbench, routes and views in `tests/TestCase.php` / `tests/__fixtures__/views`, `Http::fake` for api.bunny.net, `defer()->invoke()` to run pending purges. A second `Http::fake()` in a test does not override an earlier stub, so fake once per test (`fakeBunny()`).
