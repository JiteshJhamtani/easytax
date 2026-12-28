<?php

use App\Models\User;
use App\Services\ServiceCatalogue;
use App\Services\SidebarBadgeService;
use Symfony\Component\Process\Process;

it('searches all published pages by intent, spelling, aliases and Hindi while keeping the filter', function (): void {
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->actingAs(User::factory()->create(['role' => 'AGENT', 'is_active' => true]));
    $url = route('services.index');
    foreach (['kisan' => 'fpo-registration', 'farmer company' => 'fpo-registration', 'G.S.T.' => 'gst-registration', 'restaurant licence' => 'catalog-food-licence', 'food lisence' => 'catalog-food-licence', 'fssai' => 'catalog-food-licence', 'दुकान' => 'catalog-shop-act', 'brand logo' => 'trademark-registration', 'pvt ltd' => 'private-limited-company-registration', 'salary return' => 'itr-filing', 'how do I register my NGO' => 'ngo-trust-registration', 'import export' => 'catalog-iec-application', 'dtaa' => 'catalog-nri-advisory', 'निर्यात' => 'catalog-iec-application'] as $query => $slug) {
        $this->get($url.'?q='.urlencode($query))->assertOk()->assertSee(route('services.show', $slug), false);
    }
    $this->get($url.'?catalogue=new&q=trademark')->assertOk()->assertSee('No matching services')->assertDontSee(route('services.show', 'trademark-registration'), false);
    $this->get($url.'?q=patent')->assertOk()->assertSee('No matching services');
    $this->get($url.'?q=food')->assertSee('Register a food business');
    $this->getJson($url.'?q[]=test')->assertUnprocessable();
    $this->get($url.'?q=%3Cscript%3E')->assertSee('&lt;script&gt;', false);
    foreach ([1, 2, 3] as $page) {
        $this->get($url.'?page='.$page)->assertOk()->assertViewHas('services', fn ($items): bool => $items->getCollection()->every(fn ($item): bool => strlen($item->description) > 30 && isset(config('service_catalogue')[str_replace('catalog-', '', $item->slug)])));
    }
});

it('filters and sorts the complete catalogue using the displayed starting fees', function (): void {
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->artisan('services:publish-specialists --publish')->assertSuccessful();
    $this->actingAs(User::factory()->create(['role' => 'AGENT', 'is_active' => true]));

    $slugs = collect(ServiceCatalogue::CATEGORIES)->pluck(2)->flatten();
    expect($slugs->sort()->values()->all())->toBe(collect(config('service_catalogue'))->keys()->sort()->values()->all());
    $this->get(route('services.index'))->assertOk()->assertDontSee('View new services')->assertSee('50 services');
    $get = fn (array $filters) => $this->get(route('services.index', $filters), ['X-Service-Results' => '1'])
        ->assertOk()->assertViewIs('front.pages.services.results')->assertDontSee('id="service-search"', false);

    $get(['q' => 'import export', 'category' => 'licences', 'type' => 'application', 'fee' => 'mid'])
        ->assertSee('1,499.00')->assertSee('1 service');
    $get(['q' => 'import export', 'fee' => 'low'])->assertSee('No matching services');
    $get(['type' => 'quote', 'category' => 'audit'])->assertSee('6 services')->assertDontSee('₹');
    $get(['type' => 'tool'])->assertSee('2 services')->assertSee('Open tool');
    $get(['q' => 'gs'])->assertSee(route('services.show', 'gst-registration'), false);
    $get(['q' => 'i'])->assertSee(route('services.show', 'itr-filing'), false);
    $get(['catalogue' => 'new', 'q' => 'food', 'category' => 'licences', 'fee' => 'mid'])
        ->assertSee('Show all services')->assertSee(route('services.index', ['q' => 'food', 'category' => 'licences', 'fee' => 'mid']));
    $get(['type' => 'quote', 'sort' => 'name'])->assertSee('16 services')->assertSee('type=quote&amp;sort=name&amp;page=2', false);
    $get(['type' => 'quote', 'page' => 2])->assertViewHas('services', fn ($items): bool => $items->count() === 4);

    foreach (['lowest', 'highest'] as $sort) {
        $fees = collect();
        foreach (range(1, 5) as $page) {
            $items = $get(compact('sort', 'page'))->viewData('services');
            foreach ($items as $item) {
                $fees->push($item->kind === 'quote' || $item->price <= 0 ? INF : (float) $item->price * ($sort === 'highest' ? -1 : 1));
            }
        }
        expect($fees)->toHaveCount(50)
            ->and($fees->values()->all())->toBe($fees->sort()->values()->all())
            ->and($fees->last())->toBe(INF);
    }
    foreach (['fee', 'category', 'sort', 'type'] as $filter) {
        $this->getJson(route('services.index', [$filter => 'unknown']))->assertUnprocessable()->assertJsonValidationErrors($filter);
    }
});

it('updates the service grid without a navigation on desktop and mobile', function (): void {
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->artisan('services:publish-specialists --publish')->assertSuccessful();
    $this->actingAs(User::factory()->create(['role' => 'AGENT', 'is_active' => true]));
    $pages = ['url' => route('services.index'), 'index' => $this->get(route('services.index'))->assertOk()->getContent()];
    foreach (['', 'q=दुकान', 'q=food', 'q=food&category=gst', 'category=gst', 'type=quote', 'type=quote&page=2', 'fee=mid', 'fee=mid&sort=lowest'] as $query) {
        $pages[$query] = $this->get(route('services.index').'?'.$query, ['X-Service-Results' => '1'])->assertOk()->getContent();
    }
    $process = new Process(['node', __DIR__.'/service-catalogue.cjs'], base_path());
    $process->setInput(json_encode($pages, JSON_THROW_ON_ERROR))->setTimeout(45)->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
})->skip(! getenv('AGENT_BROWSER_PATH'), 'Requires local Playwright and AGENT_BROWSER_PATH.');
