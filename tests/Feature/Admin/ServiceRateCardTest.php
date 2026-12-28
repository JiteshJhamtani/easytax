<?php

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Models\Application;
use App\Models\Service;
use App\Models\User;
use App\Services\FormSchema;
use App\Services\ParentMarginRefundService;
use App\Services\RazorpayService;
use App\Services\ServiceRateCard;
use App\Services\SidebarBadgeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    Storage::fake('private');
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    $this->agent = User::factory()->create(['role' => 'AGENT', 'can_recruit' => true, 'is_active' => true]);
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->ratesUrl = route('admin.services.preview.rates', 'iec-application');
    $this->slug = 'catalog-iec-application';
    $this->approval = rateCardApproval('iec-application');
    $this->approval['rates']['application'] = [
        'fee' => '999.50', 'type' => 'percentage', 'commission' => '10',
    ];
});

function rateCardApproval(string $slug): array
{
    $rates = [];
    foreach (app(ServiceRateCard::class)->defaults($slug) as $key => $row) {
        $rates[$key] = ['type' => 'flat', 'commission' => 50, 'fee' => $row['fee'], 'through' => $row['through'] ?? null];
    }

    return ['operation' => 'publish', 'revision' => 0, 'approved' => 1, 'rates' => $rates];
}

it('isolates drafts and protects publication, revision and withdrawal', function (): void {
    $this->actingAs($this->agent)->postJson($this->ratesUrl, $this->approval)->assertForbidden();
    $this->actingAs(User::factory()->make(['id' => 100, 'role' => 'SUB-ADMIN', 'is_active' => true]))
        ->get(route('admin.services.preview', 'iec-application'))->assertOk()->assertDontSee('Approve and publish');
    $this->postJson($this->ratesUrl, $this->approval)->assertForbidden();
    $this->actingAs($this->admin)->postJson($this->ratesUrl, ['approved' => false] + $this->approval)->assertUnprocessable();
    $draft = ['operation' => 'draft'] + $this->approval;
    $this->post($this->ratesUrl, $draft)->assertSessionHasNoErrors()->assertRedirect();
    $this->get(route('admin.services.preview', 'iec-application'))->assertOk()->assertSee('999.50');
    $this->postJson($this->ratesUrl, $this->approval)->assertJsonValidationErrors('rates');
    $this->actingAs($this->agent)->get(route('services.show', $this->slug))->assertNotFound();
    $this->actingAs($this->admin)->post($this->ratesUrl, ['revision' => 1] + $this->approval)->assertSessionHasNoErrors();
    $service = Service::firstWhere('slug', $this->slug);
    expect($service->active)->toBeFalse();
    $this->patch(route('admin.services.toggle-status', $service))->assertNotFound();
    $draft['rates']['application']['fee'] = 500;
    $this->post($this->ratesUrl, ['revision' => 2] + $draft)->assertSessionHasNoErrors();
    $this->get(route('admin.services.preview', 'iec-application'))->assertOk()->assertSee('Published revision 2')->assertSee('Agent ₹899.55');
    $this->actingAs($this->agent)->get(route('services.show', $this->slug))->assertOk()->assertSee('Government / portal fee');
    expect(config("service_forms.$this->slug"))->toBeNull();
    $this->get(route('services.index', ['page' => 2]))->assertOk()->assertSee($this->slug);
    $this->postJson(route('services.draft.store', $this->slug), ['draft_id' => (string) Str::uuid(), 'values' => ['request' => 'application']])->assertNoContent();
    $this->actingAs($this->admin)->post($this->ratesUrl, ['operation' => 'withdraw', 'revision' => 3])->assertSessionHasNoErrors();
    $this->actingAs($this->agent)->get(route('services.show', $this->slug))->assertNotFound();
    $this->postJson(route('services.quote', $this->slug))->assertNotFound();
    $this->post(route('applications.store', $this->slug))->assertNotFound();
});

it('rejects unsafe commissions and forged tier fields', function (array $overrides): void {
    $payload = $this->approval;
    $payload['rates']['application'] = $overrides + $payload['rates']['application'];
    $this->actingAs($this->admin)->postJson($this->ratesUrl, $payload)->assertUnprocessable();
    expect(app(ServiceRateCard::class)->published('iec-application'))->toBeEmpty();
})->with([
    [['commission' => null]], [['commission' => 101]], [['commission' => -1]], [['sub_fee' => 899]],
    [['sub_commission' => null]], [['fee_paise' => 1]], [['fee' => '0.5']], [['fee' => '2.999']],
]);

it('enforces increasing bands and protects regulated limits and specialist services', function (): void {
    $this->actingAs($this->admin);
    foreach (['food-licence', 'tds-statements', 'ngo-audit', 'section-8-closure'] as $slug) {
        $payload = rateCardApproval($slug);
        if (in_array($slug, ['food-licence', 'tds-statements'], true)) {
            $payload['rates']['band_0']['through'] = 120;
        }
        $this->postJson(route('admin.services.preview.rates', $slug), $payload)->assertUnprocessable();
    }
    $payload = rateCardApproval('tds-statements');
    $payload['rates']['band_0']['through'] = 30;
    $this->post(route('admin.services.preview.rates', 'tds-statements'), $payload)->assertSessionHasNoErrors();
    $url = route('services.quote', 'catalog-tds-statements');
    $this->actingAs($this->agent);
    foreach ([30 => 99900, 31 => 249900] as $payees => $fee) {
        $this->postJson($url, ['version' => 1, 'answers' => ['payees' => $payees, 'statement' => 'resident', 'filing' => 'original']])
            ->assertOk()->assertJsonPath('fee', $fee);
    }
});

it('recalculates the selected tier at checkout and records immutable payment amounts', function (bool $sub): void {
    $this->actingAs($this->admin)->post($this->ratesUrl, $this->approval)->assertSessionHasNoErrors();
    $user = $sub ? User::factory()->create(['role' => 'AGENT', 'is_active' => true, 'parent_id' => $this->agent->id]) : $this->agent;
    if ($sub) {
        $this->actingAs($this->agent)->post(route('agent.team-pricing.tiers', 'iec-application'), [
            'version' => 1, 'sub_agent_id' => $user->id, 'rates' => ['application' => ['fee' => 1100, 'commission' => 100]],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }
    $amount = $sub ? 150000 : 139955;
    $this->actingAs($user)->postJson(route('services.quote', $this->slug), [
        'version' => 1, 'answers' => ['request' => 'application', 'existing' => 'no'],
    ])->assertOk()->assertJsonPath('payable', $amount)->assertJsonMissingPath('minimum');
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->with(Mockery::type('string'), $amount, Mockery::type('array'))
        ->andReturn(['success' => true, 'order_id' => 'order_'.Str::random(12), 'amount' => $amount, 'currency' => 'INR']);
    $this->post(route('applications.store', $this->slug), ['rate_payable' => (string) $amount, 'rate_fee' => '110000', 'rate_commission' => '10000'] + rateCardApplication())->assertSessionHasNoErrors()->assertSessionHas('razorpay_order');
    $case = Application::where('agent_id', $this->agent->id)->sole();
    expect((int) $case->expected_amount_paise)->toBe($amount)
        ->and($case->amount)->toBe('999.50')->and($case->commission_amount)->toBe('99.95')
        ->and($case->parent_margin)->toBe($sub ? '100.45' : '0.00');
    $snapshot = DB::table('application_rate_snapshots')->where('application_id', $case->id)->value('quote');
    expect(json_decode($snapshot, true)['payable'])->toBe($amount);
    $this->actingAs($this->admin)->post($this->ratesUrl, ['operation' => 'withdraw', 'revision' => 1])->assertSessionHasNoErrors();
    $case->update(['status' => ApplicationStatus::IN_PROGRESS, 'payment_status' => PaymentStatus::PAID]);
    $file = $case->fresh('media')->media->first();
    $url = route('application.files.update', [$case, $file->id]);
    $this->post($url, ['operation' => 'request', 'reason' => 'Check details'])->assertSessionHasNoErrors();
    $upload = route('services.draft.upload', ['slug' => $this->slug, 'application' => $case->id]);
    $data = ['draft_id' => (string) Str::uuid(), 'field' => $file->collection_name, 'action' => 'remove', 'correction' => 1];
    $this->actingAs($user)->postJson($upload, $data)->assertOk();
    $this->postJson($upload, ['correction' => 0] + $data)->assertNotFound();
    $this->post($url, ['operation' => 'replace', 'replacement' => UploadedFile::fake()->create('corrected.pdf', 12)])
        ->assertSessionHasNoErrors();
    expect($case->refresh()->status)->toBe(ApplicationStatus::UNDER_REVIEW);
    if ($sub) {
        $log = ParentMarginRefundService::processMarginRefund($case);
        expect((float) $log->margin_amount)->toBe(100.45)->and($log->parent_agent_id)->toBe($this->agent->id);
    }
})->with([false, true]);

it('keeps closed catalogue orders closed after retries and delayed callbacks', function (ApplicationStatus $status, PaymentStatus $payment): void {
    $this->actingAs($this->admin)->post($this->ratesUrl, $this->approval)->assertSessionHasNoErrors();
    $case = Application::factory()->create([
        'service_id' => Service::firstWhere('slug', $this->slug)->id,
        'agent_id' => $this->agent->id,
        'status' => $status, 'payment_status' => $payment,
        'payment_reference' => 'order_'.Str::random(12), 'expected_amount_paise' => 89955,
    ]);
    $this->mock(RazorpayService::class)->shouldReceive('verifyWebhook')->twice()->andReturnTrue();
    $this->actingAs($this->agent)->post(route('applications.retryPayment', $case))->assertSessionHas('error');
    $this->post(route('payment.success'), [
        'razorpay_payment_id' => 'pay_late',
        'razorpay_order_id' => $case->payment_reference,
        'razorpay_signature' => 'sig',
    ])->assertSessionHas('error');
    foreach (['payment.failed', 'payment.captured'] as $event) {
        $this->postJson(route('payment.webhook'), [
            'event' => $event,
            'payload' => ['payment' => ['entity' => [
                'id' => 'pay_late', 'order_id' => $case->payment_reference, 'amount' => 89955,
            ]]],
        ], ['X-Razorpay-Signature' => 'sig'])->assertOk();
        expect($case->refresh()->payment_status)->toBe($payment)->and($case->status)->toBe($status);
    }
    Notification::assertNothingSent();
})->with([
    [ApplicationStatus::SUBMITTED, PaymentStatus::REFUNDED],
    [ApplicationStatus::CANCELLED, PaymentStatus::PENDING],
]);

it('protects the saved amount and intervening refund during a catalogue retry', function (bool $refund): void {
    $this->actingAs($this->admin)->post($this->ratesUrl, $this->approval)->assertSessionHasNoErrors();
    $case = Application::factory()->create([
        'service_id' => Service::firstWhere('slug', $this->slug)->id,
        'agent_id' => $this->agent->id, 'payment_status' => PaymentStatus::FAILED,
        'payment_reference' => 'order_original', 'expected_amount_paise' => 89955,
    ]);
    $gateway = $this->mock(RazorpayService::class);
    $gateway->shouldReceive('fetchOrderStatus')->once()->andReturn('created');
    $gateway->shouldReceive('createOrder')->once()->with(Mockery::type('string'), 89955, Mockery::type('array'))
        ->andReturnUsing(function () use ($refund, $case): array {
            if ($refund) {
                $case->update(['payment_status' => PaymentStatus::REFUNDED]);
            }

            return ['success' => true, 'order_id' => 'order_retry', 'amount' => 89955, 'currency' => 'INR'];
        });
    $this->actingAs($this->agent)->post(route('applications.retryPayment', $case))
        ->assertSessionHas($refund ? 'error' : 'razorpay_order');
    expect($case->refresh()->payment_status)->toBe($refund ? PaymentStatus::REFUNDED : PaymentStatus::PENDING)
        ->and($case->payment_reference)->toBe($refund ? 'order_original' : 'order_retry');
})->with([false, true]);

it('blocks exceptional scope, stale quotes and coupon bypasses before payment', function (): void {
    $this->actingAs($this->admin)->post($this->ratesUrl, $this->approval)->assertSessionHasNoErrors();
    $this->actingAs($this->agent);
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->post(route('applications.store', $this->slug), [
        'contact_phone' => 'zero', 'pan_number' => 'invalid', 'ifsc_code' => 'invalid',
    ] + rateCardApplication())->assertSessionHasErrors(['contact_phone', 'pan_number', 'ifsc_code']);
    foreach ([['existing' => 'yes'], ['rate_version' => '2'], ['rate_key' => 'port'], ['coupon' => 'TEST']] as $overrides) {
        $this->post(route('applications.store', $this->slug), $overrides + rateCardApplication())->assertSessionHasErrors(isset($overrides['coupon']) ? 'applied_coupon' : 'rate');
    }
    expect(Application::where('agent_id', $this->agent->id)->exists())->toBeFalse();
});

function filingAnswers(string $slug, string $choice): array
{
    return match ($slug) {
        'design-protection' => ['applicant' => 'eligible', 'class_count' => $choice === 'multiple' ? 2 : 1],
        'food-licence' => ['food_category' => 'service'],
        'shop-act' => ['shop_timing' => $choice === 'labour' ? 'advice' : 'regular', 'employee_count' => 5],
        'sole-proprietorship' => $choice === 'filings' ? ['shop_scope' => 'regular', 'employee_count' => 5] : ['shop_scope' => 'none'],
        'copyright-filing' => ['category' => match ($choice) {
            'standard' => 'ordinary','software' => 'software','hearing' => 'support'
        }],
        'huf-setup' => ['has_pan' => 'no', 'pan_mode' => $choice === 'deed' ? 'deed' : 'paper'],
        'roc-compliance' => ['entity' => match ($choice) {
            'event' => 'single','annual' => 'pair','retainer' => 'advice'
        }, 'capital' => 100000],
        'xbrl-filing' => ['status' => 'current', 'capital' => 100000],
        default => [],
    };
}

it('submits each eligible service with its supporting documents and charges the quoted amount', function (): void {
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->times(19)
        ->andReturnUsing(fn (string $receipt, int $paise): array => [
            'success' => true, 'order_id' => 'order_'.Str::random(12), 'amount' => $paise, 'currency' => 'INR',
        ]);
    foreach (config('service_previews') as $slug => $definition) {
        if ($definition['review']) {
            continue;
        }
        $this->actingAs($this->admin)->post(route('admin.services.preview.rates', $slug), rateCardApproval($slug))
            ->assertSessionHasNoErrors();
        $service = ServiceRateCard::PREFIX.$slug;
        $card = array_values(app(ServiceRateCard::class)->published($slug))[0];
        $driver = $definition['driver'];
        $choice = isset($definition['bands']) ? '999999999999' : array_key_last($definition['fees']);
        $answers = [$driver => $choice] + ($definition['requires'] ?? []) + filingAnswers($slug, (string) $choice);
        $quote = $this->actingAs($this->agent)->postJson(route('services.quote', $service), [
            'version' => 1, 'answers' => $answers,
        ])->assertOk()->json();
        $input = $answers + [
            'draft_id' => (string) Str::uuid(), 'rate_version' => '1', 'rate_key' => $quote['key'], 'rate_payable' => (string) $quote['payable'],
            'contact_phone' => '+91 9900000000', 'email' => 'example@example.org',
        ];
        foreach ($card['schema']['sections'] as $section) {
            foreach ($section['fields'] as $field) {
                $name = $field['name'];
                if (isset($input[$name]) || ! FormSchema::visible($field, $input)) {
                    continue;
                }
                $input[$name] = match ($name) {
                    'tan' => 'ABCD12345E', 'pan_number' => 'ABCDE1234F', 'ifsc_code' => 'ABCD0123456',
                    'gstin' => '08ABCDE1234F1Z5','account_number' => '0012345678','deduction_total' => '100','challan_total' => '100',
                    default => match ($field['type']) {
                        'number' => '2', 'date' => '2026-01-01', 'select' => array_key_first($field['options']),
                        default => 'Sample',
                    },
                };
            }
        }
        foreach ($card['schema']['documents'] as $document) {
            if (FormSchema::visible($document, $input)) {
                $input['documents'][$document['name']] = [UploadedFile::fake()->create('sample.pdf', 10)];
            }
        }
        $this->post(route('applications.store', $service), $input)
            ->assertSessionHasNoErrors()->assertSessionHas('razorpay_order.amount', $quote['payable']);
        $case = Application::where('agent_id', $this->agent->id)->latest('id')->firstOrFail();
        expect($case->service->slug)->toBe($service)
            ->and($case->media->pluck('collection_name')->all())->toEqualCanonicalizing(array_keys($input['documents']));
    }
});

it('renders all eligible forms and returns only approved quotes for every tier', function (): void {
    $pages = [];
    foreach (config('service_previews') as $slug => $definition) {
        if ($definition['review']) {
            continue;
        }
        $this->actingAs($this->admin)->post(route('admin.services.preview.rates', $slug), rateCardApproval($slug))
            ->assertSessionHasNoErrors()->assertRedirect();
        $service = 'catalog-'.$slug;
        $pages[$service] = $this->actingAs($this->agent)->get(route('services.show', $service))->assertOk()->assertSee('rate-info')->getContent();
        $value = $definition['pricing'][$definition['driver']]['minimum'] ?? null;
        foreach (app(ServiceRateCard::class)->defaults($slug) as $key => $rate) {
            $answers = [$definition['driver'] => $value ?? $key] + ($definition['requires'] ?? []) + filingAnswers($slug, $key);
            $quote = $this->postJson(route('services.quote', $service), ['answers' => $answers, 'version' => 1])
                ->assertOk()->assertJsonPath('key', $key)->json();
            expect($quote['payable'])->toBe(($rate['fee'] - 50) * 100 + $quote['government'] + $quote['portal_tax']);
            $value = isset($rate['through']) ? $rate['through'] + 1 : null;
        }
    }
    expect($pages)->toHaveCount(19);
    if (getenv('AGENT_BROWSER_PATH')) {
        $process = new Process(['node', __DIR__.'/service-preview.cjs'], base_path());
        $process->setInput(json_encode($pages, JSON_THROW_ON_ERROR))->setTimeout(60)->run();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    }
});
