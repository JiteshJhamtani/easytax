<?php

use App\Models\Application;
use App\Models\Service;
use App\Models\User;
use App\Services\AgentLineageService;
use App\Services\ParentMarginRefundService;
use App\Services\RazorpayService;
use App\Services\ServiceRateCard;
use App\Services\SidebarBadgeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    Storage::fake('private');
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->root = User::factory()->create(['role' => 'AGENT', 'is_active' => true, 'can_recruit' => true]);
    $this->child = User::factory()->create(['role' => 'AGENT', 'is_active' => true, 'can_recruit' => true]);
    $this->leaf = User::factory()->create(['role' => 'AGENT', 'is_active' => true, 'can_recruit' => false]);
    AgentLineageService::assignRoot($this->root);
    AgentLineageService::assignParent($this->child, $this->root);
    AgentLineageService::assignParent($this->leaf, $this->child);
    $this->url = route('agent.team-pricing.tiers', 'iec-application');
    $this->service = 'catalog-iec-application';
    $this->quote = route('services.quote', $this->service);
    $this->answers = ['version' => 1, 'answers' => ['request' => 'application', 'existing' => 'no']];
    $this->payload = ['version' => 1, 'rates' => ['application' => ['fee' => '1100', 'commission' => '100']]];
});

it('publishes the 19 standard services once with 57 professional fees and flat commissions', function (): void {
    $before = Service::where('active', true)->orderBy('id')->get()->toArray();
    $this->artisan('services:publish-standard')->expectsOutput('Ready to publish 19 services.')->assertSuccessful();
    expect(app(ServiceRateCard::class)->published())->toBeEmpty();
    $this->artisan('services:publish-standard --publish')->expectsOutput('Published 19 services.')->assertSuccessful();
    $cards = app(ServiceRateCard::class)->published();
    expect($cards)->toHaveCount(19);
    $count = 0;
    foreach ($cards as $card) {
        expect($card['definition']['review'])->toBeFalse();
        foreach (app(ServiceRateCard::class)->defaults($card['slug']) as $key => $rate) {
            $row = $card['rates'][$key];
            expect($row['fee_paise'])->toBe($rate['fee'] * 100)
                ->and($row['commission_paise'])->toBeGreaterThan(0)->toBeLessThan($row['fee_paise'])
                ->and($row)->not->toHaveKey('sub_fee_paise');
            $count++;
        }
    }
    expect($count)->toBe(57);
    $this->artisan('services:publish-standard --publish')->expectsOutput('Published 0 services.')->assertSuccessful();
    expect(Service::where('active', true)->orderBy('id')->get()->toArray())->toBe($before)
        ->and(app(ServiceRateCard::class)->published())->toBe($cards);
    $this->actingAs($this->root)->get(route('services.index'))->assertOk()
        ->assertViewHas('services', fn ($services): bool => $services->total() === count($before) + 19);
    $this->get(route('services.index', ['catalogue' => 'new']))->assertOk()->assertSee('19 new services')->assertSee('catalogue=new')
        ->assertViewHas('services', fn ($services): bool => $services->total() === 19 && $services->getCollection()->every(fn (Service $service): bool => str_starts_with($service->slug, ServiceRateCard::PREFIX)));
    $this->get(route('agent.team-pricing.index'))->assertOk()->assertSee('Tiered services')->assertSee('Import Export Code');
    $this->get(route('services.show', 'catalog-ngo-audit'))->assertNotFound();
});

it('uses member overrides before agency defaults and lets agents restore inheritance', function (): void {
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->actingAs($this->child)->postJson($this->quote, $this->answers)->assertOk()->assertJsonPath('payable', 134900);
    $this->actingAs($this->root)->post($this->url, $this->payload)->assertSessionHasNoErrors()->assertSessionHas('success');
    $this->actingAs($this->child)->get(route('services.show', $this->service))->assertOk()->assertSee('Government / portal fee');
    $this->postJson($this->quote, $this->answers)->assertOk()->assertJsonPath('payable', 150000);
    $this->postJson($this->quote, ['version' => 1, 'answers' => ['request' => 'port', 'existing' => 'no']])->assertOk()->assertJsonPath('payable', 269900);
    $this->actingAs($this->root)->get(route('agent.team-pricing.index', ['sub_agent_id' => $this->child->id]))->assertOk()->assertSee('placeholder="1100.00"', false);
    $member = ['version' => 1, 'sub_agent_id' => $this->child->id, 'rates' => ['application' => ['fee' => '1000', 'commission' => '50']]];
    $this->post($this->url, $member)->assertSessionHasNoErrors();
    $this->actingAs($this->child)->postJson($this->quote, $this->answers)->assertOk()->assertJsonPath('payable', 145000);
    $member['rates']['application'] = ['fee' => null, 'commission' => null];
    $this->actingAs($this->root)->post($this->url, $member)->assertSessionHasNoErrors();
    $this->actingAs($this->child)->postJson($this->quote, $this->answers)->assertOk()->assertJsonPath('payable', 150000);
});

it('rejects unrelated members, invalid amounts, unknown tiers and stale revisions', function (): void {
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->actingAs($this->leaf)->postJson($this->url, $this->payload)->assertForbidden();
    $this->actingAs($this->root);
    foreach ([['sub_agent_id' => $this->leaf->id], ['version' => 2], ['rates' => ['bad' => ['fee' => 1000, 'commission' => 50]]],
        ['rates' => ['application' => ['fee' => 999, 'commission' => 151]]], ['rates' => ['application' => ['fee' => 999, 'commission' => null]]]] as $change) {
        $this->postJson($this->url, $change + $this->payload)->assertUnprocessable();
    }
    expect(DB::table('service_team_rates')->count())->toBe(0);
});

it('locks in each parent margin at checkout and rejects stale prices', function (): void {
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->actingAs($this->root)->post($this->url, $this->payload)->assertSessionHasNoErrors();
    $this->actingAs($this->child)->postJson($this->url, ['version' => 1, 'rates' => ['application' => ['fee' => 1099, 'commission' => 100]]])->assertUnprocessable();
    $this->post($this->url, ['version' => 1, 'rates' => ['application' => ['fee' => 1200, 'commission' => 100]]])->assertSessionHasNoErrors();
    $this->actingAs($this->leaf)->postJson($this->quote, $this->answers)->assertOk()->assertJsonPath('payable', 160000);
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()->with(Mockery::type('string'), 160000, Mockery::type('array'))
        ->andReturn(['success' => true, 'order_id' => 'order_team_123', 'amount' => 160000, 'currency' => 'INR']);
    $url = route('applications.store', $this->service);
    $this->post($url, ['rate_payable' => '160000', 'rate_fee' => '110000', 'rate_commission' => '10000'] + rateCardApplication())->assertSessionHasErrors('rate');
    $this->post($url, ['rate_payable' => '160000', 'rate_fee' => '120000', 'rate_commission' => '10000'] + rateCardApplication())->assertSessionHasNoErrors()->assertSessionHas('razorpay_order');
    $case = Application::where('sub_agent_id', $this->leaf->id)->sole();
    expect($case->parent_margin)->toBe('251.00');
    $this->actingAs($this->root)->post($this->url, ['version' => 1, 'rates' => ['application' => ['fee' => null, 'commission' => null]]])->assertSessionHasNoErrors();
    ParentMarginRefundService::processMarginRefund($case);
    ParentMarginRefundService::processMarginRefund($case);
    expect($case->marginLogs()->count())->toBe(2)
        ->and((float) $case->marginLogs()->where('parent_agent_id', $this->root->id)->value('margin_amount'))->toBe(151.0)
        ->and((float) $case->marginLogs()->where('parent_agent_id', $this->child->id)->value('margin_amount'))->toBe(100.0);
});
