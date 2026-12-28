<?php

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Models\Application;
use App\Models\User;
use App\Services\RazorpayService;
use App\Services\ServiceRateCard;
use App\Services\SidebarBadgeService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('private');
    Notification::fake();
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $this->actingAs($this->agent);
});

it('matches the filing schedule and never applies commission to government charges', function (): void {
    $design = ['work' => 'response', 'class_count' => 1];
    $food = ['operation' => 'ordinary', 'food_category' => 'service'];
    $shop = ['work' => 'new', 'jurisdiction' => 'rajasthan', 'shop_timing' => 'regular'];
    $cases = [
        ['iec-application', ['request' => 'application', 'existing' => 'no'], 500, 0, 1349],
        ['design-protection', ['applicant' => 'eligible'] + $design, 1000, 0, 7299],
        ['design-protection', ['applicant' => 'other'] + $design, 4000, 0, 10299],
        ['design-protection', ['applicant' => 'other', 'work' => 'multiple', 'class_count' => 3], 12000, 0, 25899],
        ['food-licence', ['turnover' => 15000000] + $food, 100, 0, 949],
        ['food-licence', ['turnover' => 15000001] + $food, 2000, 0, 4649],
        ['food-licence', ['turnover' => 500000000, 'food_category' => 'large'] + $food, 5000, 0, 7649],
        ['food-licence', ['turnover' => 500000001] + $food, 7500, 1350, 15149],
        ['copyright-filing', ['work' => 'standard', 'category' => 'ordinary'], 500, 0, 2249],
        ['copyright-filing', ['work' => 'software', 'category' => 'commercial'], 2000, 0, 6499],
        ['huf-setup', ['has_pan' => 'no', 'work' => 'pan', 'pan_mode' => 'digital'], 72, 0, 2722],
        ['huf-setup', ['has_pan' => 'no', 'work' => 'pan', 'pan_mode' => 'paper'], 107, 0, 2757],
        ['roc-compliance', ['work' => 'annual', 'status' => 'current', 'entity' => 'pair', 'capital' => 10000000], 1200, 0, 7949],
        ['xbrl-filing', ['framework' => 'standalone', 'status' => 'current', 'capital' => 499999], 300, 0, 2949],
        ['tax-planning', ['work' => 'review'], 0, 0, 1749],
    ];
    foreach ([0 => 5000, 10 => 5000, 11 => 20000, 50 => 20000, 51 => 50000, 100 => 50000, 101 => 150000] as $n => $fee) {
        $cases[] = ['shop-act', ['employee_count' => $n] + $shop, $fee, 0, $fee + 849];
    }
    foreach ($cases as [$slug,$answers,$charge,$tax,$net]) {
        $result = $this->postJson(route('services.quote', 'catalog-'.$slug), ['answers' => $answers, 'version' => 1, 'government' => 0, 'payable' => 1])
            ->assertOk()->assertJsonPath('government', $charge * 100)->assertJsonPath('portal_tax', $tax * 100)
            ->assertJsonPath('payable', $net * 100)->json();
        expect($result['total'])->toBe($result['fee'] + ($tax + $charge) * 100)
            ->and($result['total'] - $result['commission'])->toBe($result['payable']);
    }
    $this->get(route('services.index', ['q' => 'import export']))->assertOk()->assertSee('1,499.00')->assertSee('Total fee from');
    $this->get(route('services.show', 'catalog-design-protection'))->assertOk()->assertSee('Design applicant category')
        ->assertSee('Number of design applications')->assertDontSee('Government charges are separate');
});

it('stops unpriced and inconsistent requests before payment', function (): void {
    foreach ([
        ['design-protection', ['work' => 'response', 'applicant' => 'unknown', 'class_count' => 1]],
        ['design-protection', ['work' => 'filing', 'applicant' => 'eligible', 'class_count' => 2]],
        ['shop-act', ['work' => 'new', 'jurisdiction' => 'rajasthan', 'shop_timing' => 'advice', 'employee_count' => 1]],
        ['copyright-filing', ['work' => 'standard', 'category' => 'support']],
        ['food-licence', ['turnover' => 1, 'operation' => 'ordinary', 'food_category' => 'other']],
        ['xbrl-filing', ['framework' => 'standalone', 'status' => 'other', 'capital' => 100]],
        ['roc-compliance', ['work' => 'annual', 'status' => 'current', 'entity' => 'other', 'capital' => 100]],
        ['huf-setup', ['has_pan' => 'no', 'work' => 'pan', 'pan_mode' => 'deed']],
        ['huf-setup', ['has_pan' => 'yes', 'work' => 'pan', 'pan_mode' => 'paper']],
        ['sole-proprietorship', ['work' => 'filings', 'shop_scope' => 'regular']],
    ] as [$slug,$answers]) {
        $this->postJson(route('services.quote', 'catalog-'.$slug), ['answers' => $answers, 'version' => 1])->assertUnprocessable();
    }
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->post(route('applications.store', 'catalog-iec-application'), ['rate_payable' => '84900', 'government' => 0] + rateCardApplication())->assertSessionHasErrors('rate');
});

it('keeps existing orders intact when an admin changes a filing fee and checks refund reconciliation', function (): void {
    $slug = 'catalog-iec-application';
    $gateway = $this->mock(RazorpayService::class);
    $gateway->shouldReceive('createOrder')->once()->with(Mockery::type('string'), 134900, Mockery::type('array'))
        ->andReturn(['success' => true, 'amount' => 134900, 'currency' => 'INR', 'order_id' => 'order_inclusive']);
    $this->post(route('applications.store', $slug), ['rate_payable' => '134900', 'government' => 1] + rateCardApplication())
        ->assertSessionHasNoErrors()->assertSessionHas('razorpay_order.amount', 134900);
    $case = Application::where('agent_id', $this->agent->id)->sole();
    expect($case->amount)->toBe('999.00')->and($case->commission_amount)->toBe('150.00')
        ->and((int) $case->expected_amount_paise)->toBe(134900);
    $this->get(route('agent.applications.show', $case))->assertOk()->assertSee('Payment breakdown')->assertSee('1,499.00')->assertSee('1,349.00')->assertSee('What’s included in the total fee?');
    $cards = app(ServiceRateCard::class);
    $rates = [];
    foreach ($cards->editor('iec-application')['rates'] as $key => $row) {
        $rates[$key] = array_intersect_key($row, array_flip(['fee', 'type', 'commission']));
    }
    $data = ['operation' => 'draft', 'revision' => 1, 'rates' => $rates, 'official' => ['new' => 550]];
    $url = route('admin.services.preview.rates', 'iec-application');
    $this->actingAs($this->admin)->postJson($url, ['official' => ['forged' => 100]] + $data)->assertUnprocessable();
    $this->post($url, $data)->assertSessionHasNoErrors();
    $this->get(route('admin.services.preview', 'iec-application'))->assertOk()->assertSee('official[new]', false);
    expect(array_values($cards->published('iec-application'))[0]['official']['new'])->toBe(500);
    $this->post($url, ['operation' => 'publish', 'revision' => 2, 'approved' => 1] + $data)->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->postJson(route('services.quote', $slug), ['answers' => ['request' => 'application', 'existing' => 'no'], 'version' => 3])
        ->assertOk()->assertJsonPath('payable', 139900);
    expect($cards->snapshot($case->id)['government'])->toBe(50000);
    $case->update(['status' => ApplicationStatus::CANCELLED, 'payment_status' => PaymentStatus::PAID]);
    $refund = route('admin.applications.updatePaymentStatus', $case);
    $this->actingAs($this->admin)->get(route('admin.applications.show', $case))->assertOk()->assertSee('1,349.00');
    $this->patchJson($refund, ['payment_status' => 'REFUNDED'])->assertJsonValidationErrors('filing_charge_reconciled');
    $this->patch($refund, ['payment_status' => 'REFUNDED', 'filing_charge_reconciled' => '1'])->assertSessionHasNoErrors();
    expect($case->refresh()->payment_status)->toBe(PaymentStatus::REFUNDED);
});

it('records partial and pending refunds without reversing a whole catalogue payment', function (): void {
    $id = array_key_first(app(ServiceRateCard::class)->published('iec-application'));
    $case = Application::factory()->create([
        'agent_id' => $this->agent->id, 'service_id' => $id, 'expected_amount_paise' => 134900,
        'payment_status' => PaymentStatus::PAID, 'payment_reference' => 'order_refund_iec',
    ]);
    $this->mock(RazorpayService::class)->shouldReceive('verifyWebhook')->times(3)->andReturnTrue();
    foreach ([['refund.created', 134900, 'full'], ['refund.processed', 84900, 'partial'], ['refund.processed', 134900, 'full']] as $i => [$event,$amount,$state]) {
        $this->postJson(route('payment.webhook'), ['event' => $event, 'payload' => [
            'payment' => ['entity' => ['id' => 'pay_iec', 'order_id' => 'order_refund_iec', 'amount_refunded' => $amount, 'refund_status' => $state]],
            'refund' => ['entity' => ['id' => 'refund_'.$i, 'amount' => $amount]],
        ]], ['X-Razorpay-Signature' => 'sig'])->assertOk();
        expect($case->refresh()->payment_status)->toBe($i === 2 ? PaymentStatus::REFUNDED : PaymentStatus::PAID);
    }
    $this->assertDatabaseHas('payment_logs', ['application_id' => $case->id, 'event' => 'refund.processed', 'status' => 'review']);
});

it('summarises agent charges and keeps an itemised record for admins', function (): void {
    $receipt = [
        'reason' => 'Annual support', 'charge_label' => 'No filing charge for this scope',
        'fee' => 200000, 'government' => 0, 'portal_tax' => 0, 'total' => 200000, 'commission' => 20000, 'payable' => 180000,
    ];
    $this->view('components.form.service-receipt', compact('receipt'))
        ->assertSeeInOrder(['Annual support', 'Total fee', '2,000.00', 'Commission deducted', '200.00', 'Net payment', '1,800.00'])
        ->assertDontSee('No filing charge')->assertDontSee('Government / portal fee')->assertDontSee('Professional fee')
        ->assertDontSee('<details', false);
    $this->view('components.form.service-receipt', ['receipt' => $receipt, 'itemized' => true])
        ->assertSee('Government / portal fee')->assertSee('No filing charge');
    $receipt = ['government' => 50000, 'portal_tax' => 9000, 'charge_label' => 'Filing', 'total' => 259000, 'payable' => 239000] + $receipt;
    $this->view('components.form.service-receipt', compact('receipt'))
        ->assertSeeInOrder(['2,590.00', '2,390.00', 'What’s included in the total fee?', '2,000.00', '500.00', '90.00']);
});
