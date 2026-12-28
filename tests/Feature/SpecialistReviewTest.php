<?php

use App\Models\Application;
use App\Models\User;
use App\Services\AgentLineageService;
use App\Services\FormSchema;
use App\Services\RazorpayService;
use App\Services\ServicePreview;
use App\Services\ServiceRateCard;
use App\Services\SidebarBadgeService;
use App\Services\SpecialistReview;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('private');
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    $this->other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->artisan('services:publish-specialists')->expectsOutput('Ready to enable 16 specialist services.')->assertSuccessful();
    $this->artisan('services:publish-specialists --publish')->assertSuccessful();
    $this->offer = ['action' => 'offer', 'scope' => 'Review the grant accounts within ten days', 'charges' => 'Portal charges', 'government' => '250', 'portal_tax' => '45', 'fee' => '2000', 'commission' => '100', 'valid_days' => 2, 'revision' => 0];
});

function specialistInput(string $slug): array
{
    $schema = app(ServicePreview::class)->schema($slug);
    $input = ['draft_id' => (string) Str::uuid(), 'contact_phone' => '+919900000000', 'email' => 'client@example.org', 'rate_payable' => '1'];
    foreach ($schema['sections'] as $section) {
        foreach ($section['fields'] as $field) {
            if (FormSchema::visible($field, $input)) {
                $input[$field['name']] ??= match ($field['name']) {
                    'pan_number' => 'ABCDE1234F', 'gstin' => '08ABCDE1234F1Z5',
                    default => match ($field['type']) {
                        'number' => '2000000','date' => '2026-01-10','select' => array_key_first($field['options']),default => 'Sample',
                    }
                };
            }
        }
    }
    foreach ($schema['documents'] as $doc) {
        if (FormSchema::visible($doc, $input)) {
            $input['documents'][$doc['name']] = [UploadedFile::fake()->create('proof.pdf', 10)];
        }
    }

    return $input;
}

it('opens all specialist forms without publishing fixed rates or taking payment', function (): void {
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->artisan('services:publish-specialists --publish')->expectsOutput('Enabled 0 specialist services.')->assertSuccessful();
    $this->actingAs($this->agent);
    expect(SpecialistReview::enabled())->toHaveCount(16);
    $this->get(route('services.index', ['q' => 'patent']))->assertSee('Request a quote');
    $pages = [];
    foreach (SpecialistReview::enabled() as $slug) {
        $key = 'catalog-'.$slug;
        $pages[$key] = $this->get(route('services.show', $key))->assertOk()->assertSee('Request a quote')->assertDontSee('Submit &amp; Pay', false)->assertDontSee('id="rate-info"', false)->getContent();
        $this->postJson(route('services.quote', $key), [])->assertNotFound();
        $this->post(route('applications.store', $key), specialistInput($slug))->assertSessionHasNoErrors()->assertRedirect(route('agent.reviews.index'));
    }
    if (getenv('AGENT_BROWSER_PATH')) {
        $process = new Process(['node', __DIR__.'/Admin/service-preview.cjs'], base_path());
        $process->setInput(json_encode($pages, JSON_THROW_ON_ERROR))->setTimeout(60)->run();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    }
    expect(Application::where('agent_id', $this->agent->id)->where('expected_amount_paise', 0)->count())->toBe(16);
    $this->get(route('agent.reviews.index'))->assertOk()->assertSee('Awaiting specialist review');
    $this->actingAs($this->admin)->get(route('admin.reviews.index'))->assertOk()->assertSee('Issue quote');
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->getJson(route('admin.services.datatable', ['length' => 100]))->assertOk()->assertSee('catalog-ngo-audit')->assertSee('By quote')->assertSee('catalog-iec-application')->assertSee('By tier');
    $this->actingAs($this->agent)->get(route('services.index'))->assertOk()->assertViewHas('services', fn ($items): bool => $items->total() === 50);
    $this->get(route('services.index', ['catalogue' => 'new']))->assertOk()->assertSee('35 new services');
});

it('locks the accepted total and prevents bypass, expired offers, stale versions and duplicate payments', function (): void {
    $gateway = $this->mock(RazorpayService::class);
    $gateway->shouldReceive('fetchOrderStatus')->with('order_review')->once()->andReturn('attempted');
    $gateway->shouldReceive('createOrder')->once()->withArgs(fn (string $id, int $amount): bool => $amount === 219500)
        ->andReturn(['success' => true, 'order_id' => 'order_review', 'amount' => 219500, 'currency' => 'INR']);
    $input = specialistInput('ngo-audit');
    $url = route('applications.store', 'catalog-ngo-audit');
    $this->actingAs($this->agent)->post($url, $input)->assertRedirect(route('agent.reviews.index'));
    $this->post($url, $input)->assertSessionHas('success');
    $case = Application::where('agent_id', $this->agent->id)->sole();
    $admin = route('admin.reviews.update', $case);
    $agent = route('agent.reviews.update', $case);
    $pay = route('applications.retryPayment', $case);
    $accept = ['action' => 'accept', 'revision' => 1, 'payable' => 219500];
    $this->post($pay)->assertSessionHas('error');
    $this->get(route('agent.applications.show', $case))->assertOk()->assertDontSee('Pay Now to Complete');
    $this->postJson($admin, $this->offer)->assertForbidden();
    $limited = User::factory()->create(['role' => 'SUB-ADMIN', 'is_active' => true]);
    $this->actingAs($limited)->get(route('admin.reviews.index'))->assertForbidden();
    $this->postJson($admin, $this->offer)->assertForbidden();
    $this->actingAs($this->admin)->postJson($admin, ['commission' => 2001] + $this->offer)->assertUnprocessable();
    $this->post($admin, $this->offer)->assertSessionHasNoErrors()->assertSessionHas('success');
    $this->postJson($admin, $this->offer)->assertConflict();
    $this->actingAs($this->other)->get(route('agent.reviews.index'))->assertDontSee('Review the grant accounts');
    $this->postJson($agent, $accept)->assertForbidden();
    $this->actingAs($this->agent)->get(route('agent.reviews.index'))->assertOk()->assertSee('2,195.00');
    $this->postJson($agent, ['payable' => 100] + $accept)->assertConflict();
    $this->travel(3)->days();
    $this->postJson($agent, $accept)->assertConflict();
    $this->actingAs($this->admin)->post($admin, ['revision' => 1] + $this->offer)->assertSessionHas('success');
    $this->actingAs($this->agent)->postJson($agent, $accept)->assertConflict();
    $accept['revision'] = 2;
    $this->post($agent, $accept)->assertRedirect(route('agent.applications.show', $case));
    $this->postJson($agent, $accept)->assertConflict();
    expect($case->fresh()->expected_amount_paise)->toBe(219500);
    $this->post($pay)->assertSessionHas('razorpay_order.amount', 219500);
    $this->post($pay)->assertSessionHas('razorpay_order.order_id', 'order_review');
});

it('passes specialist pricing through each parent without marking up filing charges', function (): void {
    $middle = User::factory()->create(['role' => 'AGENT', 'is_active' => true, 'can_recruit' => true]);
    AgentLineageService::assignRoot($this->other);
    AgentLineageService::assignParent($middle, $this->other);
    AgentLineageService::assignParent($this->agent, $middle);
    $this->actingAs($this->agent)->post(route('applications.store', 'catalog-ngo-audit'), specialistInput('ngo-audit'))->assertSessionHasNoErrors();
    $case = Application::where('sub_agent_id', $this->agent->id)->sole();
    $url = route('agent.reviews.update', $case);
    $this->actingAs($this->admin)->post(route('admin.reviews.update', $case), $this->offer)->assertSessionHas('success');
    $price = ['action' => 'price', 'revision' => 1, 'fee' => 2300, 'commission' => 200, 'government' => 0];
    $this->actingAs($middle)->postJson($url, $price)->assertForbidden();
    $this->actingAs($this->other)->postJson($url, ['fee' => 1500] + $price)->assertUnprocessable();
    $this->post($url, $price)->assertSessionHas('success');
    $this->actingAs($middle)->post($url, ['revision' => 2, 'fee' => 2500] + $price)->assertSessionHas('success');
    $this->actingAs($this->agent)->post($url, ['revision' => 3, 'action' => 'accept', 'payable' => 259500])->assertSessionHas('success');
    $snapshot = app(ServiceRateCard::class)->snapshot($case->id);
    expect(array_column($snapshot['margins'], 'paise'))->toBe([20000, 20000])
        ->and($snapshot['government'])->toBe(25000)->and($case->fresh()->expected_amount_paise)->toBe(259500);
});

it('routes an exceptional standard case for review without letting a priced case bypass checkout', function (): void {
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $url = route('applications.store', 'catalog-iec-application');
    $this->actingAs($this->agent)->postJson(route('services.quote', 'catalog-iec-application'), ['version' => 1, 'answers' => ['existing' => 'yes', 'request' => 'application']])
        ->assertUnprocessable()->assertJsonPath('review_available', true);
    $this->post($url, ['rate_key' => '__specialist_request'] + rateCardApplication())->assertSessionHasErrors('rate');
    $this->post($url, ['rate_key' => '__specialist_request', 'existing' => 'yes'] + rateCardApplication())->assertRedirect(route('agent.reviews.index'));
    $case = Application::where('agent_id', $this->agent->id)->sole();
    $this->actingAs($this->other)->postJson(route('agent.reviews.update', $case), ['action' => 'decline', 'revision' => 0])->assertForbidden();
    $this->actingAs($this->agent)->post(route('agent.reviews.update', $case), ['action' => 'decline', 'revision' => 0])->assertSessionHas('success');
    $this->post(route('applications.retryPayment', $case))->assertSessionHas('error');
    expect(DB::table('specialist_reviews')->where('application_id', $case->id)->value('status'))->toBe('declined');
});
