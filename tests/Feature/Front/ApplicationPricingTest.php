<?php

use App\Models\Application;
use App\Models\Service;
use App\Models\User;
use App\Services\ApplicationPricing;
use App\Services\FormValidator;
use App\Services\RazorpayService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($this->agent);
});

function pricingTestService(string $slug, array $rows): Service
{
    $service = Service::firstWhere('slug', $slug) ?? Service::factory()->create(['slug' => $slug]);
    $service->update(['active' => true]);
    $service->pricingRules()->delete();
    $service->pricingRules()->createMany($rows);

    return $service;
}

function pricingTestGstDetails(): array
{
    return [
        'financial_year' => '2025-2026', 'firm_name' => 'Example', 'contact_person' => 'Example',
        'gst_number' => '22ABCDE1234F1ZA', 'pan_number' => 'ABCDE1234F',
        'mobile' => '9999999999', 'email' => 'agent@example.test',
    ];
}

it('selects the highest applicable fee and records all ITR income sources for the CA', function (string $type, string $applicant): void {
    $service = pricingTestService('itr-filing', [
        ['base_price' => 350, 'commission_amount' => 50],
        ['itr_business' => 'yes', 'turnover' => 'more_than_20l', 'base_price' => 1770, 'commission_amount' => 1200],
        ['itr_capital_gains' => 'yes', 'base_price' => 3540, 'commission_amount' => 2400],
    ]);

    $this->get(route('services.show', $service->slug))->assertOk()
        ->assertSeeTextInOrder(['Income Tax Return Form', 'Client details', 'Self', 'Customer', 'Bank accounts', 'Financial / tax year', 'Main income source of client', 'Call the agent only', 'Remarks', 'Documents (if available)', 'Submit & Pay', 'Fee summary'])
        ->assertSee('agent-intake.css')->assertSee('agent-intake.js')->assertSee('name="bank_account_type_4"', false)
        ->assertDontSeeText('VLE details')->assertDontSee('name="itr_year_2"', false);
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->withArgs(fn (string $receipt, int $amount, array $notes): bool => $amount === 114000)
        ->andReturn(['success' => true, 'amount' => 114000, 'currency' => 'INR', 'order_id' => 'order_itr_'.$type]);

    $this->post(route('applications.store', $service->slug), [
        'pan_number' => 'ABCDE1234F',
        'first_name' => 'Sample', 'last_name' => 'Client', 'father_name' => 'Example',
        'date_of_birth' => '01-01-1990', 'aadhaar_number' => '123456789012',
        'email' => 'client@example.test', 'mobile' => '9999999999',
        'address' => 'Example Road', 'pin_code' => '302017',
        'primary_bank' => 1, 'applicant_authorization' => '1',
        'type_user' => $type, 'itr_year_1' => '2025-26', 'income_over_250k' => 'yes',
        'has_salary' => 'yes', 'has_business' => 'yes', 'has_capital_gains' => 'yes',
        'turnover' => 'more_than_20l', 'bank_account_type' => 'savings',
        'bank_account_number' => '1234567890', 'ifsc_code' => 'SBIN0001234',
    ])->assertSessionHasNoErrors()->assertSessionHas('razorpay_order.amount', 114000);

    $case = Application::where('agent_id', $this->agent->id)->sole();
    expect($case->form_data['applicant_name'])->toBe('Sample Client')
        ->and($case->form_data['primary_bank'])->toBe(1);
    expect($case->form_data['filing_summary'])->toBe($applicant.' · ITR · FY 2025-26 · Salary + Business / Other income + Capital gains')
        ->and((float) $case->commission_amount)->toBe(2400.0);
})->with([['vle', 'Self'], ['user', 'Customer']]);

it('uses the confirmed monthly count for the annual fee', function (int $count, int $price, int $commission): void {
    $service = pricingTestService('gst-annual-package', [
        ['turnover' => 'less_than_15', 'base_price' => 3000, 'commission_amount' => 600],
        ['turnover' => 'more_than_15', 'base_price' => 6000, 'commission_amount' => 1000],
    ]);
    $this->get(route('services.show', $service->slug))->assertOk()->assertSeeText('Expected bills per month');
    $values = app(FormValidator::class)->validate($service->slug, pricingTestGstDetails() + [
        'frequency_of_return' => 'monthly', 'monthly_bill_count' => (string) $count, 'turnover' => 'less_than_15',
    ]);
    expect(ApplicationPricing::quote($service, $values))->toBe(['price' => (float) $price, 'commission' => (float) $commission]);
})->with([[0, 3000, 600], [14, 3000, 600], [15, 6000, 1000], [16, 6000, 1000]]);

it('matches GST returns before the fallback and distinguishes GSTR-4 from Regular annual rules', function (): void {
    $service = pricingTestService('gst-return-filing', [
        ['gst_type' => 'Any', 'base_price' => 399, 'commission_amount' => 100],
        ['gst_type' => 'regular', 'frequency' => 'quarterly', 'turnover' => 'upto_35', 'plan' => 'one_time', 'base_price' => 1990, 'commission_amount' => 397],
        ['gst_type' => 'composition', 'frequency' => 'annual', 'turnover' => 'with_turnover', 'base_price' => 890, 'commission_amount' => 177],
    ]);
    $this->get(route('services.show', $service->slug))->assertOk()->assertSeeText('Open Annual GST Package')->assertDontSee('name="plan"', false);
    $quote = ApplicationPricing::quote($service, ['gst_type' => 'regular', 'annual_turnover_range' => 'upto_35', 'frequency_of_return' => 'quarterly', 'plan' => 'one_time']);
    expect($quote)->toBe(['price' => 1990.0, 'commission' => 397.0]);
    $annual = ['gst_type' => 'composition', 'annual_turnover_range' => 'with_turnover', 'frequency_of_return' => 'annual_gstr4'];
    expect(ApplicationPricing::quote($service, $annual)['price'])->toBe(890.0);
});

it('rejects invalid monthly volumes', function (string $amount): void {
    app(FormValidator::class)->validate('gst-annual-package', pricingTestGstDetails() + ['frequency_of_return' => 'monthly', 'monthly_bill_count' => $amount]);
})->with(['-1', '0.5', ''])->throws(ValidationException::class);

it('tracks four consecutive GST quarters across the financial year without changing the subscription expiry', function (): void {
    $service = pricingTestService('gst-annual-package', []);
    $data = app(FormValidator::class)->validate($service->slug, pricingTestGstDetails() + [
        'frequency_of_return' => 'quarterly', 'monthly_bill_count' => '15', 'starting_quarter' => 'q4',
    ]);
    $case = Application::factory()->make(['service_id' => $service->id, 'form_data' => $data, 'submitted_at' => '2025-12-17']);
    $case->setRelation('service', $service);
    $periods = $case->gst_monthly_filings;
    expect(array_column($periods, 'month_key'))->toBe(['2026-03', '2026-06', '2026-09', '2026-12'])
        ->and($data['turnover'])->toBe('more_than_15');
    $case->form_data = $data + ['gst_monthly_filings' => $periods];
    expect($case->gst_annual_expiry_date->toDateString())->toBe('2026-12-17');
});

it('validates Nil returns and drops stale period choices', function (): void {
    $input = array_replace(pricingTestGstDetails(), [
        'financial_year' => '2025-26', 'gst_type' => 'composition',
        'annual_turnover_range' => 'nil_turnover', 'frequency_of_return' => 'annual_gstr4',
        'month' => 'april', 'quarter' => 'q2',
    ]);
    $data = app(FormValidator::class)->validate('gst-return-filing', $input);
    expect($data)->not->toHaveKeys(['month', 'quarter'])
        ->and($data['plan'])->toBe('one_time');

    $input['annual_turnover_range'] = 'with_turnover';
    expect(fn () => app(FormValidator::class)->validate('gst-return-filing', $input))->toThrow(ValidationException::class);
});

it('renders the admin pricing controls for the three dynamic forms', function (string $slug, string $expected): void {
    $service = pricingTestService($slug, [['base_price' => 300, 'commission_amount' => 30]]);
    $admin = User::factory()->create(['role' => 'ADMIN']);
    $this->actingAs($admin)->get(route('admin.services.edit', $service))
        ->assertSuccessful()->assertSeeText($expected);
})->with([
    ['itr-filing', 'Self'],
    ['gst-annual-package', 'Bills per month'],
    ['gst-return-filing', 'Annual GSTR-4'],
]);

it('rejects missing authorization and an incomplete primary refund account', function (): void {
    $service = pricingTestService('itr-filing', []);
    $this->post(route('applications.store', $service->slug), ['primary_bank' => 3, 'ifsc_code_3' => 'INVALID'])
        ->assertSessionHasErrors(['applicant_authorization', 'ifsc_code_3', 'bank_account_number_3', 'bank_account_type_3']);
});

it('retains new builder fields on the customized ITR page', function (): void {
    $service = pricingTestService('itr-filing', []);
    $section = config('service_forms.itr-filing.sections.personal_details');
    $section['fields'][] = ['type' => 'text', 'label' => 'Extra client field', 'name' => 'extra_client'];
    config(['service_forms.itr-filing.sections.personal_details' => $section]);
    $this->get(route('services.show', $service->slug))->assertOk()->assertSee('name="extra_client"', false);
});

it('looks up postal and bank codes through the authenticated service routes', function (): void {
    Http::fake([
        'api.postalpincode.in/*' => Http::response([['Status' => 'Success', 'PostOffice' => [['State' => 'Rajasthan', 'District' => 'Jaipur']]]]),
        'ifsc.razorpay.com/*' => Http::response(['BANK' => 'Example Bank', 'BRANCH' => 'Jaipur']),
    ]);
    $this->getJson(route('services.lookup.pincode', '302017'))->assertOk()->assertJson(['state_slug' => 'rajasthan', 'city' => 'Jaipur']);
    $this->getJson(route('services.lookup.ifsc', 'SBIN0001234'))->assertOk()->assertJson(['display' => 'Example Bank (Jaipur)']);
    $this->getJson(route('services.lookup.ifsc', 'INVALID'))->assertUnprocessable();
});

it('resumes only the signed in agent’s unexpired draft and excludes secrets and consent', function (): void {
    $service = pricingTestService('itr-filing', []);
    $id = (string) Str::uuid();
    $resume = route('services.draft.resume', $service->slug);
    $this->postJson(route('services.draft.store', $service->slug), [
        'draft_id' => $id, 'values' => ['first_name' => 'Example', 'it_password' => 'private', 'applicant_authorization' => '1'],
    ])->assertNoContent();
    $this->get(route('services.show', $service->slug))->assertOk()->assertSeeText('Resume');
    $this->post($resume, ['draft_id' => $id])->assertRedirect(route('services.show', $service->slug))
        ->assertSessionHas('_old_input', ['draft_id' => $id, 'first_name' => 'Example']);
    $other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($other)->post($resume, ['draft_id' => $id])->assertNotFound();
    $this->travel(8)->days();
    $this->actingAs($this->agent)->post($resume, ['draft_id' => $id])->assertNotFound();
});

it('requires property proof on a new GST registration', function (): void {
    $service = pricingTestService('gst-registration', []);
    $this->get(route('services.show', $service->slug))->assertOk()->assertSeeText('Consent / Shared');
    $this->post(route('applications.store', $service->slug), ['type_of_property' => 'consent'])
        ->assertSessionHasErrors('documents.address_proof')->assertSessionDoesntHaveErrors('type_of_property');
});

it('limits returning client details and suggestions to that agent and checks both identifiers', function (): void {
    $service = pricingTestService('itr-filing', []);
    $match = ['pan_number' => 'ABCDE1234F', 'mobile' => '9999999999'];
    Application::factory()->create([
        'service_id' => $service->id, 'agent_id' => $this->agent->id,
        'form_data' => $match + ['last_name' => 'ExampleClient', 'ifsc_code' => 'SBIN0001234', 'it_password' => 'secret'],
    ]);
    $url = route('services.returning-client');
    $this->get(route('services.show', $service->slug))->assertSee('ExampleClient');
    $this->postJson($url, $match)->assertExactJson(['client' => ['last_name' => 'ExampleClient', 'ifsc_code' => 'SBIN0001234']]);
    $this->postJson($url, ['mobile' => '8888888888'] + $match)->assertExactJson(['client' => []]);
    $other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($other)->postJson($url, $match)->assertExactJson(['client' => []]);
    $this->get(route('services.show', $service->slug))->assertDontSee('ExampleClient');
});
