<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kraenkvisuell\StatamicBunnyCache\Warm\WarmOrder;
use Kraenkvisuell\StatamicBunnyCache\WarmPage;
use Kraenkvisuell\StatamicBunnyCache\WarmSite;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\StaticCaching\WarmableUrls;

class FeaturedProjects
{
    /** @return list<string> */
    public function __invoke(): array
    {
        return ['/projects/zeta'];
    }
}

beforeEach(function () {
    Http::preventStrayRequests();

    Collection::make('pages')->routes('{parent_uri}/{slug}')->structureContents(['root' => true])->save();
    Collection::make('clients')->routes('/clients/{slug}')->sortField('title')->sortDirection('asc')->save();
    Collection::make('projects')->routes('/projects/{slug}')->save();

    $entry = fn ($collection, $slug, $data = []) => tap(Entry::make()->collection($collection)->id($slug)->slug($slug)->data(['title' => ucfirst($slug), ...$data]))->save();

    $pages = [
        $entry('pages', 'home'),
        $entry('pages', 'agency'),
        $entry('pages', 'imprint'),
        $entry('pages', 'references', ['is_references_page' => true]),
        $entry('pages', 'draft')->published(false)->save() ? Entry::find('draft') : null,
    ];

    Collection::findByHandle('pages')->structure()->in('default')->tree(
        collect($pages)->map(fn ($page) => ['entry' => $page->id()])->all(),
    )->save();

    foreach (['acme', 'bcorp', 'cinc'] as $client) {
        $entry('clients', $client);
    }

    foreach (['alpha', 'beta', 'gamma', 'zeta'] as $project) {
        $entry('projects', $project);
    }

    Http::fake([
        'localhost/references' => Http::response('<main><a href="/clients/cinc">C</a><a href="http://localhost/clients/acme#top">A</a><a href="mailto:x@y.z">Mail</a><a href="https://elsewhere.test/clients/bcorp">Elsewhere</a></main>'),
        'localhost/clients/cinc' => Http::response('<a href="/projects/gamma">G</a>'),
        'localhost/clients/acme' => Http::response('<a href="/projects/beta">B</a><a href="/projects/alpha">A</a>'),
        'localhost/clients/bcorp' => Http::response('<a href="/projects/zeta">Z</a>'),
        'localhost' => Http::response('<nav><a href="/imprint">Imprint</a></nav><a href="/agency">Agency</a>'),
        '*' => Http::response('ok'),
    ]);
});

function warmTiers(array $order): array
{
    return collect((new WarmOrder($order))->tiers())
        ->map(fn ($urls) => array_map(fn ($url) => str_replace('http://localhost', '', $url) ?: '/', $urls))
        ->all();
}

it('orders the pages by the configured rules and warms the rest after them', function () {
    $tiers = warmTiers([
        '/',
        '{entry:is_references_page}',
        'links:/ nav',
        'collection:pages',
        'links:{entry:is_references_page}',
        '/clients/*',
        'links:/clients/*',
        FeaturedProjects::class,
    ]);

    expect($tiers['/'])->toBe(['/'])
        ->and($tiers['{entry:is_references_page}'])->toBe(['/references'])
        ->and($tiers['links:/ nav'])->toBe(['/imprint'])
        ->and($tiers['collection:pages'])->toBe(['/agency'])
        // only links to pages the site knows, in document order
        ->and($tiers['links:{entry:is_references_page}'])->toBe(['/clients/cinc', '/clients/acme'])
        ->and($tiers['/clients/*'])->toBe(['/clients/bcorp'])
        // every client page read in the order of the tiers so far
        ->and($tiers['links:/clients/*'])->toBe(['/projects/gamma', '/projects/beta', '/projects/alpha', '/projects/zeta'])
        ->and($tiers[FeaturedProjects::class])->toBe([])
        ->and($tiers['rest'])->not->toContain('/draft', '/', '/projects/zeta');
});

it('warms custom routes too where Statamic lists them', function () {
    expect(warmTiers([])['rest'])->toContain('/about', '/plain', '/agency');
})->skip(! class_exists(WarmableUrls::class), 'Statamic before WarmableUrls knows only entry URLs.');

it('takes collections in their sort order and a missing flag as nothing', function () {
    $tiers = warmTiers(['{entry:is_contact_page}', 'collection:clients', 'collection:nope']);

    expect($tiers['{entry:is_contact_page}'])->toBe([])
        ->and($tiers['collection:clients'])->toBe(['/clients/acme', '/clients/bcorp', '/clients/cinc']);
});

it('queues one warm request per page in that order', function () {
    Queue::fake();
    config([
        'queue.default' => 'redis',
        'statamic.static_caching.warm_queue' => 'recache',
        'bunny-cache.warm.order' => ['/projects/zeta', '/'],
    ]);

    $this->artisan('statamic:bunny:warm', ['--queue' => true])->assertSuccessful();

    $urls = Queue::pushed(WarmPage::class)->map(fn (WarmPage $job) => $job->url)->values()->all();

    expect(array_slice($urls, 0, 2))->toBe(['http://localhost/projects/zeta', 'http://localhost'])
        ->and($urls)->toContain('http://localhost/clients/acme')
        ->and(count($urls))->toBe(count(array_unique($urls)));
    Queue::assertPushedOn('recache', WarmPage::class);
});

it('lists the tiers without warming on a dry run, and requests the pages without --queue', function () {
    Queue::fake();
    config(['bunny-cache.warm.order' => ['/agency']]);

    $this->artisan('statamic:bunny:warm', ['--dry-run' => true])
        ->expectsOutputToContain('http://localhost/agency')
        ->assertSuccessful();
    Http::assertNothingSent();

    $this->artisan('statamic:bunny:warm')->assertSuccessful();

    $requested = Http::recorded()->map(fn ($pair) => $pair[0]->url())->values()->all();
    expect($requested[0])->toBe('http://localhost/agency')
        ->and($requested)->toContain('http://localhost/clients/cinc');
    Queue::assertNothingPushed();
});

it('runs the queued warm command for the whole site', function () {
    Queue::fake();
    config(['queue.default' => 'redis', 'bunny-cache.warm.order' => ['/']]);

    (new WarmSite)->handle();

    expect(Queue::pushed(WarmPage::class)->first()->url)->toBe('http://localhost');
});
