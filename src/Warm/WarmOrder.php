<?php

namespace Kraenkvisuell\StatamicBunnyCache\Warm;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as Collections;
use Statamic\Facades\Entry as Entries;
use Statamic\Facades\Site;
use Statamic\Query\Builder;
use Statamic\StaticCaching\WarmableUrls;
use Throwable;

/**
 * The URLs `bunny:warm` visits, in tiers built from `bunny-cache.warm.order`, followed by every
 * other URL Statamic would warm. A URL is listed once, in the first tier that has it. Only URLs
 * Statamic knows (published entries, and on newer Statamic versions terms and custom routes) are
 * listed, so links to the CP, files, mail addresses or other sites never get in.
 *
 * Rules (strings, or the class name of an invokable returning URLs or paths):
 *  - `/about`: a path, below every site's root; `https://…`: an absolute URL
 *  - `/blog/*`: every known URL below the prefix (in the order of the tiers so far, then sorted)
 *  - `collection:blog`: the collection's entries in tree order, or by its sort field
 *  - `links:/` (`links:/ nav`): the links on that page (inside that element), top to bottom; a
 *    wildcard reads every matching page, in the order of the tiers so far
 *  - `{entry:field}` anywhere in a rule: the URL of every entry whose field is truthy
 */
class WarmOrder
{
    /** Pages `links:` reads at the same time. */
    private const CONCURRENCY = 10;

    /** @var list<string>|null */
    private ?array $known = null;

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param  list<string>  $rules
     */
    public function __construct(private readonly array $rules, private readonly bool $verify = true, private readonly int $timeout = 60) {}

    /**
     * @return array<string, list<string>> rule => URLs, with "rest" last
     */
    public function tiers(): array
    {
        $tiers = [];
        $done = [];

        foreach ($this->rules as $rule) {
            $urls = array_values(array_diff(array_unique($this->resolve($rule, $done)), $done));
            $tiers[$rule] = $urls;
            $done = [...$done, ...$urls];
        }

        $tiers['rest'] = array_values(array_diff($this->known(), $done));

        return $tiers;
    }

    /**
     * @return list<string>
     */
    public function urls(): array
    {
        return array_merge(...array_values($this->tiers()));
    }

    /**
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param  list<string>  $done
     * @return list<string>
     */
    private function resolve(string $rule, array $done): array
    {
        if (class_exists($rule)) {
            /** @var iterable<mixed> $result */
            $result = app($rule)();
            $urls = [];

            foreach ($result as $url) {
                if (is_string($url)) {
                    $urls = [...$urls, ...$this->absolute($url)];
                }
            }

            return $urls;
        }

        return collect($this->expandPlaceholders($rule))
            ->flatMap(fn (string $rule) => $this->resolveRule($rule, $done))
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $done
     * @return list<string>
     */
    private function resolveRule(string $rule, array $done): array
    {
        if (str_starts_with($rule, 'collection:')) {
            return $this->collectionUrls(substr($rule, strlen('collection:')));
        }

        if (str_starts_with($rule, 'links:')) {
            $parts = preg_split('/\s+/', trim(substr($rule, strlen('links:'))));
            $element = $parts[1] ?? null;

            return $this->links($this->matching($parts[0], $done), $element);
        }

        return $this->matching($rule, $done);
    }

    /**
     * `{entry:field}` becomes the URL of every published entry whose field is truthy.
     *
     * @return list<string>
     */
    private function expandPlaceholders(string $rule): array
    {
        if (! preg_match('/\{entry:([\w-]+)\}/', $rule, $match)) {
            return [$rule];
        }

        /** @var Builder $query */
        $query = Entries::query();
        $urls = $query->where($match[1], true)->get()
            ->filter(fn (Entry $entry) => $this->warmable($entry))
            ->map(fn (Entry $entry) => $entry->absoluteUrl())
            ->values();

        if ($urls->isEmpty()) {
            $this->warnings[] = "No entry has {$match[1]} set ({$rule}).";
        }

        return $urls->flatMap(fn ($url) => $this->expandPlaceholders(str_replace($match[0], $url, $rule)))->all();
    }

    /**
     * Known URLs matching a path or URL, `*` as wildcard; a path without one is taken as is.
     *
     * @param  list<string>  $done
     * @return list<string>
     */
    private function matching(string $pattern, array $done): array
    {
        $patterns = $this->absolute($pattern);

        if (! str_contains($pattern, '*')) {
            return $patterns;
        }

        $matches = array_values(array_filter(
            [...$done, ...$this->known()],
            fn (string $url) => collect($patterns)->contains(fn ($pattern) => fnmatch($pattern, $url)),
        ));

        return array_values(array_unique($matches));
    }

    /**
     * @return list<string>
     */
    private function collectionUrls(string $handle): array
    {
        $collection = Collections::findByHandle($handle);

        if (! $collection) {
            $this->warnings[] = "There is no collection {$handle}.";

            return [];
        }

        if ($collection->hasStructure()) {
            return Site::all()
                ->flatMap(fn ($site) => $collection->structure()->in($site->handle())?->flattenedPages() ?? [])
                ->map(fn ($page) => $page->entry())
                ->filter(fn ($entry) => $entry instanceof Entry && $this->warmable($entry))
                ->map(fn (Entry $entry) => $entry->absoluteUrl())
                ->filter()
                ->values()
                ->all();
        }

        /** @var Builder $query */
        $query = Entries::query();

        return $query
            ->where('collection', $handle)
            ->orderBy($collection->sortField() ?? 'title', $collection->sortDirection() ?? 'asc')
            ->get()
            ->filter(fn (Entry $entry) => $this->warmable($entry))
            ->map(fn (Entry $entry) => $entry->absoluteUrl())
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Known URLs linked on the pages (inside `$element`, e.g. `nav`), page by page in document
     * order. The pages are read in parallel, a few at a time.
     *
     * @param  list<string>  $pages
     * @return list<string>
     */
    private function links(array $pages, ?string $element): array
    {
        $urls = [];

        foreach (array_chunk($pages, self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $page) => $pool->timeout($this->timeout)
                    ->withOptions(['verify' => $this->verify])
                    ->withHeaders(['User-Agent' => 'statamic-bunny-cache warmer'])
                    ->get($page),
                $chunk,
            ));

            foreach ($chunk as $index => $page) {
                $response = $responses[$index] ?? null;

                if (! $response instanceof Response) {
                    $error = $response instanceof Throwable ? $response->getMessage() : 'no response';
                    $this->warnings[] = "Couldn't read the links on {$page}: {$error}";

                    continue;
                }

                if (! $response->successful()) {
                    $this->warnings[] = "Couldn't read the links on {$page}: status {$response->status()}.";

                    continue;
                }

                $urls = [...$urls, ...$this->linksIn($response->body(), $page, $element)];
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @return list<string>
     */
    private function linksIn(string $html, string $page, ?string $element): array
    {
        $document = new DOMDocument;
        $internalErrors = libxml_use_internal_errors(true);
        $document->loadHTML($html ?: '<html></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($internalErrors);

        $query = $element ? '//'.$element.'//a[@href]' : '//a[@href]';
        $nodes = (new DOMXPath($document))->query($query) ?: [];
        $known = array_flip($this->known());
        $urls = [];

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $url = $this->resolveHref($node->getAttribute('href'), $page);

            if ($url !== null && isset($known[$url])) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    private function resolveHref(string $href, string $page): ?string
    {
        $href = trim(strtok($href, '#') ?: '');

        if ($href === '') {
            return null;
        }

        if (str_starts_with($href, '//')) {
            $href = (parse_url($page, PHP_URL_SCHEME) ?: 'https').':'.$href;
        } elseif (str_starts_with($href, '/')) {
            $href = parse_url($page, PHP_URL_SCHEME).'://'.parse_url($page, PHP_URL_HOST)
                .(parse_url($page, PHP_URL_PORT) ? ':'.parse_url($page, PHP_URL_PORT) : '').$href;
        } elseif (! preg_match('#^https?://#', $href)) {
            return null;
        }

        return $this->normalize($href);
    }

    /**
     * A path below every site's root, or an absolute URL as it is.
     *
     * @return list<string>
     */
    private function absolute(string $url): array
    {
        if (preg_match('#^https?://#', $url)) {
            return [$this->normalize($url)];
        }

        return Site::all()
            ->map(fn ($site) => $this->normalize(rtrim($site->absoluteUrl(), '/').'/'.ltrim($url, '/')))
            ->unique()
            ->values()
            ->all();
    }

    /** Without a trailing slash, like Statamic's entry URLs (the home page too). */
    private function normalize(string $url): string
    {
        return rtrim($url, '/');
    }

    /**
     * Every URL Statamic would warm: published entries, and (Statamic versions with
     * WarmableUrls) taxonomies, terms and custom routes.
     *
     * @return list<string>
     */
    private function known(): array
    {
        if ($this->known !== null) {
            return $this->known;
        }

        // resolves the URLs of structured entries in one go (like static:warm)
        Collections::whereStructured()->each(fn ($collection) => $collection->structure()->trees()->each->tree());

        $urls = Entries::all()
            ->filter(fn (Entry $entry) => $this->warmable($entry))
            ->map(fn (Entry $entry) => $entry->absoluteUrl());

        if (class_exists(WarmableUrls::class)) {
            $urls = $urls->merge(app(WarmableUrls::class)->all());
        }

        return $this->known = $urls->filter(fn ($url) => is_string($url) && $url !== '')
            ->map(fn (string $url) => $this->normalize($url))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function warmable(Entry $entry): bool
    {
        return $entry->published() && ! $entry->private() && ! $entry->isRedirect() && $entry->absoluteUrl();
    }
}
