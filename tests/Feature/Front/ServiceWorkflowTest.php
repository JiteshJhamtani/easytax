<?php

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Models\Application;
use App\Models\Service;
use App\Models\SubAgentServicePricing;
use App\Models\User;
use App\Notifications\DocumentCorrection;
use App\Services\AgentFormDrafts;
use App\Services\AgentLineageService;
use App\Services\ApplicationDocumentService;
use App\Services\ApplicationPricing;
use App\Services\ClientIdentity;
use App\Services\DraftAttachments;
use App\Services\EasyTaxToolBridge;
use App\Services\FormSchema;
use App\Services\FormValidator;
use App\Services\RazorpayService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

dataset('agent service forms', [
    'section-8-company', 'fpo-registration', 'ngo-trust-registration',
    'itr-filing', 'gst-registration', 'gst-return-filing',
    'private-limited-company-registration', 'partnership-firm-registration',
    'msme-udyam-registration', 'testing', 'gst-annual-package',
    'llp-registration', 'opc-registration', 'trademark-registration',
]);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Notification::fake();
    Storage::fake('private');
    $this->agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($this->agent);
});

function workflowService(string $slug): Service
{
    $service = Service::firstWhere('slug', $slug) ?? Service::factory()->create(['slug' => $slug]);
    $service->update(['active' => true, 'price' => 700, 'commission_type' => 'flat', 'commission_value' => 100]);
    $service->pricingRules()->delete();

    return $service;
}

function workflowPayload(string $slug, array $overrides = []): array
{
    $config = config("service_forms.$slug");
    $payload = $overrides;
    foreach ($config['sections'] as $section) {
        foreach ($section['fields'] as $field) {
            $name = $field['name'];
            if (isset($payload[$name]) || ! FormSchema::visible($field, $payload)) {
                continue;
            }
            if (preg_match('/^(director|member|partner)_(\d+)_/', $name, $match) && $match[2] > ($payload['number_of_'.$match[1].'s'] ?? 0)) {
                continue;
            }
            if ((! $field['required'] && ! str_starts_with($field['validation'] ?? '', 'required')) || in_array($name, ['turnover', 'quarter', 'starting_quarter'], true)) {
                continue;
            }
            $payload[$name] = match (true) {
                $name === 'pan_number' => 'ABCDE1234F',
                $name === 'gst_number' => '22ABCDE1234F1ZA',
                $name === 'aadhaar_number' => '123456789012',
                $name === 'pin_code' => '302017',
                $name === 'ifsc_code' => 'SBIN0001234',
                $name === 'bank_account_number' => '1234567890',
                $name === 'has_business', $name === 'has_capital_gains' => 'no',
                $name === 'date_of_birth', $field['type'] === 'date' => '1990-01-01',
                str_contains($name, 'mobile') => '9999999999',
                $field['type'] === 'email', str_contains($name, 'email') => 'sample@example.test',
                $field['type'] === 'select' => (string) array_key_first($field['options']),
                str_contains($field['validation'] ?? '', 'max:100') => '50',
                $field['type'] === 'number', str_contains($field['validation'] ?? '', 'numeric') => '100000',
                default => 'Example',
            };
        }
    }

    foreach ($config['documents'] ?? [] as $document) {
        if (! FormSchema::visible($document, $payload)) {
            continue;
        }
        if (($payload['membership_mode'] ?? null) === 'grouped' && preg_match('/_\d+$/', $document['name'])) {
            continue;
        }
        foreach (['number_of_directors', 'number_of_members', 'number_of_partners'] as $count) {
            if (isset($payload[$count]) && preg_match('/_(\d+)$/', $document['name'], $match) && $match[1] > $payload[$count]) {
                continue 2;
            }
        }
        if ($document['required'] && ($slug !== 'gst-return-filing' || ! in_array($payload['annual_turnover_range'], ['nil', 'nil_turnover']))) {
            $ext = $document['mimes'][0];
            $payload['documents'][$document['name']] = UploadedFile::fake()->create('sample.'.$ext, 12);
        }
    }
    if ($slug === 'itr-filing') {
        $payload += ['primary_bank' => '1', 'applicant_authorization' => '1'];
    }

    if ($slug === 'gst-registration') {
        $payload += ['gst_reminder_choice' => ['yes']];
    }

    return $payload;
}

it('processes each form from entry through payment, operator assignment and completion', function (string $slug): void {
    $service = workflowService($slug);
    $page = $this->get(route('services.show', $slug))->assertOk()->assertSee('class="agent-form"', false);
    $payload = workflowPayload($slug);
    foreach (array_keys($payload) as $key) {
        if ($key !== 'documents') {
            $page->assertSee('name="'.$key.($key === 'gst_reminder_choice' ? '[]' : '').'"', false);
        }
    }

    $gateway = $this->mock(RazorpayService::class);
    $gateway->shouldReceive('createOrder')->once()
        ->withArgs(fn (string $receipt, int $amount, array $notes): bool => $amount === 60000)
        ->andReturn(['success' => true, 'amount' => 60000, 'currency' => 'INR', 'order_id' => 'order_mock_'.$service->id]);

    $this->post(route('applications.store', $slug), $payload)
        ->assertSessionHasNoErrors()->assertSessionHas('razorpay_order.amount', 60000);
    $case = Application::where('agent_id', $this->agent->id)->sole();
    expect($case->service_id)->toBe($service->id)
        ->and($case->payment_status)->toBe(PaymentStatus::PENDING)
        ->and($case->form_data)->not->toHaveKey('documents');
    foreach ($payload as $key => $value) {
        if ($key === 'gst_reminder_choice') {
            expect($case->gst_whatsapp_consent['granted'])->toBeTrue();
        } elseif ($key === 'documents') {
            foreach (array_keys($value) as $collection) {
                expect($case->getMedia($collection))->toHaveCount(1);
            }
        } else {
            expect($case->form_data)->toHaveKey($key);
        }
    }

    $gateway->shouldReceive('verifySignature')->once()->andReturn(true);
    $gateway->shouldReceive('fetchPayment')->once()->andReturn([
        'id' => 'pay_test', 'order_id' => $case->payment_reference, 'amount' => 60000, 'status' => 'captured',
    ]);
    $this->post(route('payment.success'), [
        'razorpay_order_id' => $case->payment_reference, 'razorpay_payment_id' => 'pay_test', 'razorpay_signature' => 'test',
    ])->assertRedirect();
    expect($case->refresh()->payment_status)->toBe(PaymentStatus::PAID)
        ->and($case->status)->toBe(ApplicationStatus::SUBMITTED);
    $this->get(route('agent.applications.show', $case))->assertOk();
    $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    $operator = User::factory()->create(['role' => 'TEAM', 'is_active' => true]);
    $this->actingAs($admin)->get(route('admin.applications.show', $case))->assertOk();
    $this->postJson(route('admin.applications.assign-team', $case->id), ['team_id' => $operator->id])
        ->assertOk()->assertJson(['success' => true]);
    $this->actingAs($operator)->get(route('team.applications.show', $case->id))->assertOk();
    $this->post(route('team.applications.status', $case->id), ['status' => 'IN_PROGRESS'])->assertSessionHasNoErrors();
    $this->post(route('team.applications.status', $case->id), ['status' => 'COMPLETED'])->assertSessionHasNoErrors();
    expect($case->refresh()->status)->toBe(ApplicationStatus::COMPLETED);
    $this->actingAs($this->agent)->get(route('agent.applications.show', $case))->assertOk();
})->with('agent service forms');

it('stops incomplete applications before creating an order', function (string $slug): void {
    workflowService($slug);
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->post(route('applications.store', $slug), [])->assertSessionHasErrors();
    expect(Application::where('agent_id', $this->agent->id)->exists())->toBeFalse();
})->with('agent service forms');

it('rejects missing mandatory documents', function (string $slug): void {
    $payload = workflowPayload($slug);
    $name = array_key_first($payload['documents']);
    unset($payload['documents'][$name]);
    try {
        app(FormValidator::class)->validate($slug, $payload);
        $this->fail('Missing document accepted: '.$name);
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('documents.'.$name);
    }
})->with(['section-8-company', 'gst-registration', 'private-limited-company-registration', 'msme-udyam-registration', 'llp-registration', 'trademark-registration']);

it('checks a tool is active before generating the external handoff', function (string $slug): void {
    $service = workflowService($slug);
    $response = $this->get(route('services.show', $slug))->assertRedirect();
    $target = parse_url($response->headers->get('Location'));
    expect($target['path'])->toBe('/'.$slug.'-generator')->and($target['query'])->toContain('sig=');
    $service->update(['active' => false]);
    $this->get(route('services.show', $slug))->assertNotFound();
})->with(['project-report', 'balance-sheet']);

it('rejects unsupported uploads on optional and required slots', function (string $slug): void {
    $payload = workflowPayload($slug);
    $field = config("service_forms.$slug.documents")[0]['name'];
    $payload['documents'][$field] = UploadedFile::fake()->create('wrong.txt', 1, 'text/plain');
    try {
        app(FormValidator::class)->validate($slug, $payload);
        $this->fail('Unsupported attachment accepted');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey('documents.'.$field);
    }
})->with('agent service forms');

it('drops stale repeated details and rejects counts outside the configured range', function (string $slug, string $kind): void {
    $payload = workflowPayload($slug);
    $payload[$kind.'_8_name'] = 'Previous';
    $validator = app(FormValidator::class);
    expect($validator->validate($slug, $payload))->not->toHaveKey($kind.'_8_name');
    $payload['number_of_'.$kind.'s'] = '9';
    expect(fn () => $validator->validate($slug, $payload))->toThrow(ValidationException::class);
})->with([
    ['section-8-company', 'director'], ['ngo-trust-registration', 'director'], ['private-limited-company-registration', 'director'],
    ['llp-registration', 'partner'], ['partnership-firm-registration', 'partner'], ['fpo-registration', 'member'],
]);

it('uses the same assigned agent restrictions for preview and checkout', function (): void {
    $service = workflowService('itr-filing');
    $other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $coupon = DB::table('coupons')->insertGetId([
        'code' => 'ONLYMATCH', 'bonus_amount' => 25, 'target_agents' => json_encode([$other->id]),
    ]);
    $this->postJson(route('agent.validate_coupon'), ['code' => 'ONLYMATCH', 'service_slug' => $service->slug])
        ->assertOk()->assertJson(['valid' => false]);
    $payload = workflowPayload($service->slug) + ['applied_coupon' => 'ONLYMATCH'];
    $this->post(route('applications.store', $service->slug), $payload)->assertSessionHasErrors('applied_coupon');
    $this->assertDatabaseHas('coupons', ['id' => $coupon, 'total_used' => 0]);
    $this->actingAs($other)->postJson(route('agent.validate_coupon'), ['code' => 'ONLYMATCH', 'service_slug' => $service->slug])
        ->assertOk()->assertJson(['valid' => true]);
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->withArgs(fn (string $receipt, int $amount, array $notes): bool => $amount === 57500)
        ->andReturn(['success' => true, 'amount' => 57500, 'currency' => 'INR', 'order_id' => 'order_coupon']);
    $this->post(route('applications.store', $service->slug), $payload)->assertSessionHas('razorpay_order.amount', 57500);
    $this->assertDatabaseHas('coupons', ['id' => $coupon, 'total_used' => 1]);
});

it('does not silently charge full price when the applied coupon disappeared', function (): void {
    $service = workflowService('gst-registration');
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->post(route('applications.store', $service->slug), workflowPayload($service->slug) + ['applied_coupon' => 'REVOKED'])
        ->assertSessionHasErrors('applied_coupon');
});

it('retries using the original confirmed order amount including the company minimum', function (): void {
    $case = Application::factory()->create([
        'agent_id' => $this->agent->id, 'amount' => 1770, 'commission_amount' => 1200,
        'sub_agent_id' => User::factory()->create()->id, 'sub_agent_amount' => 500, 'sub_agent_commission' => 100,
        'expected_amount_paise' => 57000, 'payment_status' => PaymentStatus::FAILED, 'payment_reference' => null,
    ]);
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->withArgs(fn (string $receipt, int $amount, array $notes): bool => $amount === 57000)
        ->andReturn(['success' => true, 'amount' => 57000, 'currency' => 'INR', 'order_id' => 'order_retry']);
    $this->post(route('applications.retryPayment', $case))->assertSessionHas('razorpay_order.amount', 57000);
});

it('requires a valid client mobile for form submissions', function (string $slug): void {
    $input = workflowPayload($slug);
    $input['mobile'] = 'ABCDEFGHIJ';
    expect(fn () => app(FormValidator::class)->validate($slug, $input))->toThrow(ValidationException::class);
})->with(['itr-filing', 'gst-registration', 'gst-return-filing', 'gst-annual-package', 'msme-udyam-registration']);

it('keeps a single application and order attempt for repeated draft submissions', function (bool $success): void {
    $service = workflowService('itr-filing');
    $data = workflowPayload($service->slug) + ['draft_id' => (string) Str::uuid()];
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->andReturn(['success' => $success, 'amount' => 60000, 'currency' => 'INR', 'order_id' => 'order_draft']);
    $response = $this->post(route('applications.store', $service->slug), $data)->assertSessionHasNoErrors();
    $case = Application::where('agent_id', $this->agent->id)->sole();
    if ($success) {
        $response->assertSessionHas('razorpay_order.amount', 60000);
    } else {
        $response->assertRedirect(route('agent.applications.show', $case))->assertSessionHas('error');
        expect($case->payment_status)->toBe(PaymentStatus::FAILED);
    }
    $this->post(route('applications.store', $service->slug), $data)->assertRedirect(route('agent.applications.show', $case));
    expect(Application::where('agent_id', $this->agent->id)->count())->toBe(1);
})->with([true, false]);

it('stops retry for a cancelled application', function (): void {
    $case = Application::factory()->create(['agent_id' => $this->agent->id, 'status' => ApplicationStatus::CANCELLED]);
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->post(route('applications.retryPayment', $case))->assertSessionHas('error');
});

it('rolls the five ITR years in April and rejects paused years and unrelated proof', function (): void {
    $this->travelTo(now('Asia/Kolkata')->setDate(2027, 3, 31)->startOfDay());
    $field = ['automatic_years' => true, 'options' => []];
    expect(array_key_first(FormSchema::years($field)['options']))->toBe('2025-26');
    $this->travel(1)->day();
    $years = FormSchema::years($field)['options'];
    expect($years)->toHaveCount(5)->and($years['2026-27'])->toBe('FY 2026–27 (AY 2027–28)');
    $payload = workflowPayload('itr-filing');
    $validator = app(FormValidator::class);
    $payload['documents']['other_documents'] = [UploadedFile::fake()->create('income.xlsx', 10)];
    $validator->validate('itr-filing', $payload);
    $payload['documents']['broker_statement'] = UploadedFile::fake()->create('gains.csv', 10);
    expect(fn () => $validator->validate('itr-filing', $payload))->toThrow(ValidationException::class);
    $payload['has_capital_gains'] = 'yes';
    $validator->validate('itr-filing', $payload);
    foreach (config('service_forms.itr-filing.sections') as $key => $section) {
        foreach ($section['fields'] as $index => $item) {
            if ($item['name'] === 'itr_year_1') {
                config(["service_forms.itr-filing.sections.$key.fields.$index.disabled_years" => [$payload['itr_year_1']]]);
            }
        }
    }
    expect(fn () => $validator->validate('itr-filing', $payload))->toThrow(ValidationException::class);
});

it('requires the matching GST premises document alongside five core proofs', function (string $kind, string $key): void {
    $slug = 'gst-registration';
    $payload = workflowPayload($slug, ['type_of_property' => $kind]);
    expect($payload['documents'])->toHaveCount(6)->toHaveKeys(['address_proof', 'passport_photo', 'cancelled_cheque', 'pan_card', 'aadhaar_card', $key]);
    app(FormValidator::class)->validate($slug, $payload);
    unset($payload['documents'][$key]);
    $payload['documents'][$kind === 'own' ? 'consent_letter' : 'ownership_proof'] = UploadedFile::fake()->create('wrong.pdf', 1);
    expect(fn () => app(FormValidator::class)->validate($slug, $payload))->toThrow(ValidationException::class);
})->with([['own', 'ownership_proof'], ['rented', 'rent_agreement'], ['leased', 'lease_agreement'], ['consent', 'consent_letter']]);

it('requires the first bill on non-nil returns and checks the quarterly quote', function (): void {
    $slug = 'gst-return-filing';
    $payload = workflowPayload($slug, ['gst_type' => 'regular', 'frequency_of_return' => 'quarterly', 'quarter' => 'q1', 'annual_turnover_range' => 'upto_35']);
    $data = app(FormValidator::class)->validate($slug, $payload);
    $service = Service::firstWhere('slug', $slug);
    if ($service && $service->pricingRules()->exists()) {
        expect(ApplicationPricing::quote($service, $data))->toEqual(['price' => 9450, 'commission' => 1884]);
    }
    unset($payload['documents']);
    expect(fn () => app(FormValidator::class)->validate($slug, $payload))->toThrow(ValidationException::class);
    $payload['annual_turnover_range'] = 'nil';
    app(FormValidator::class)->validate($slug, $payload);
});

it('allows all thirty annual bill slots and keeps the manual band', function (): void {
    $payload = workflowPayload('gst-annual-package', ['monthly_bill_count' => '14']);
    for ($i = 1; $i <= 30; $i++) {
        $payload['documents']['bill_doc_'.$i] = UploadedFile::fake()->create('bill.pdf', 10);
    }
    expect(app(FormValidator::class)->validate('gst-annual-package', $payload)['turnover'])->toBe('less_than_15');
    $payload['documents']['bill_doc_31'] = UploadedFile::fake()->create('bill.pdf', 10);
    expect(fn () => app(FormValidator::class)->validate('gst-annual-package', $payload))->toThrow(ValidationException::class);
});

it('checks every selected person, rejects surplus documents and requires non-owner NOC', function (string $slug, string $person, int $proofs): void {
    $count = 'number_of_'.$person.'s';
    $validator = app(FormValidator::class);
    foreach (['2', '8'] as $n) {
        $payload = workflowPayload($slug, [$count => $n, 'office_ownership' => 'leased']);
        expect($payload['documents'])->toHaveCount($proofs * (int) $n + 2)->toHaveKey('noc_from_owner');
        $validator->validate($slug, $payload);
        foreach (['noc_from_owner', 'pan_card_'.$n, 'passport_photo_'.$n] as $file) {
            $invalid = $payload;
            unset($invalid['documents'][$file]);
            expect(fn () => $validator->validate($slug, $invalid))->toThrow(ValidationException::class);
        }
        $payload[$count] = '2';
        $payload['documents']['pan_card_3'] = UploadedFile::fake()->create('extra.pdf', 1);
        expect(fn () => $validator->validate($slug, $payload))->toThrow(ValidationException::class);
    }
})->with([
    ['section-8-company', 'director', 4], ['ngo-trust-registration', 'director', 3],
    ['llp-registration', 'partner', 4], ['private-limited-company-registration', 'director', 4], ['partnership-firm-registration', 'partner', 3],
]);

it('requires eight OPC proofs plus conditional NOC', function (): void {
    foreach (['own' => 8, 'consent' => 9, 'rented' => 9] as $kind => $total) {
        $payload = workflowPayload('opc-registration', ['office_ownership' => $kind]);
        expect($payload['documents'])->toHaveCount($total);
        app(FormValidator::class)->validate('opc-registration', $payload);
        unset($payload['documents']['nominee_pan']);
        expect(fn () => app(FormValidator::class)->validate('opc-registration', $payload))->toThrow(ValidationException::class);
    }
});

it('accepts a consolidated FPO list above eight members without individual details', function (): void {
    $slug = 'fpo-registration';
    $payload = workflowPayload($slug, ['membership_mode' => 'grouped', 'total_members' => '120']);
    $data = app(FormValidator::class)->validate($slug, $payload + ['member_1_name' => 'stale']);
    expect($data)->not->toHaveKeys(['number_of_members', 'member_1_name'])->and($data['total_members'])->toBe('120');
    unset($payload['documents']['identity_proof_members']);
    expect(fn () => app(FormValidator::class)->validate($slug, $payload))->toThrow(ValidationException::class);
});

it('checks conditional registration evidence', function (string $slug, array $overrides, string $key): void {
    $payload = workflowPayload($slug, $overrides);
    expect($payload['documents'])->toHaveKey($key);
    app(FormValidator::class)->validate($slug, $payload);
    unset($payload['documents'][$key]);
    expect(fn () => app(FormValidator::class)->validate($slug, $payload))->toThrow(ValidationException::class);
})->with([
    ['fpo-registration', ['number_of_members' => '8'], 'pan_card_8'],
    ['msme-udyam-registration', ['gst_number' => '22ABCDE1234F1ZA'], 'gst_certificate'],
    ['trademark-registration', ['trademark_type' => 'sound_mark'], 'sound_recording'],
    ['trademark-registration', ['trademark_type' => 'color_mark'], 'color_evidence'],
    ['trademark-registration', ['trademark_type' => 'device_mark'], 'trademark_logo_file'],
    ['trademark-registration', ['current_usage_status' => 'already_in_use'], 'user_affidavit_evidence'],
    ['trademark-registration', ['entity_type' => 'msme'], 'msme_startup_certificate'],
    ['trademark-registration', ['entity_type' => 'startup'], 'msme_startup_certificate'],
    ['trademark-registration', ['entity_type' => 'llp'], 'board_resolution'],
    ['trademark-registration', ['entity_type' => 'private_limited'], 'board_resolution'],
]);

it('isolates draft files, replaces a saved proof and transfers it to a single checkout', function (): void {
    $slug = 'gst-registration';
    workflowService($slug);
    $id = (string) Str::uuid();
    $input = workflowPayload($slug) + ['draft_id' => $id];
    $service = app(DraftAttachments::class);
    foreach (['one.pdf', 'two.pdf'] as $name) {
        $this->post(route('services.draft.store', $slug), ['draft_id' => $id, 'values' => '{}', 'documents' => ['pan_card' => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%%EOF")]])->assertNoContent();
    }
    $entry = $service->listing($this->agent->id, $slug, $id)['pan_card'];
    expect($entry['items'][0]['name'])->toBe('two.pdf');
    $input['retained'] = ['pan_card' => $entry['revision']];
    unset($input['documents']['pan_card']);
    $other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($other)->post(route('applications.store', $slug), $input)->assertSessionHasErrors('documents.pan_card');
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()->andReturn(['success' => true, 'amount' => 60000, 'currency' => 'INR', 'order_id' => 'order_saved']);
    $this->actingAs($this->agent)->post(route('applications.store', $slug), $input)->assertSessionHasNoErrors();
    expect(Application::where('agent_id', $this->agent->id)->sole()->getMedia('pan_card'))->toHaveCount(1)
        ->and($service->listing($this->agent->id, $slug, $id))->toBeEmpty();
    Storage::disk('private')->assertMissing($entry['items'][0]['path']);
});

it('expires private files and purges them after seven days', function (): void {
    $slug = 'itr-filing';
    $id = (string) Str::uuid();
    $files = app(DraftAttachments::class);
    $files->update($this->agent->id, $slug, $id, ['pan' => UploadedFile::fake()->create('proof.pdf', 8)], []);
    $saved = $files->listing($this->agent->id, $slug, $id);
    $this->travel(8)->days();
    expect($files->listing($this->agent->id, $slug, $id))->toBeEmpty();
    $files->purge();
    Storage::disk('private')->assertMissing($saved['pan']['items'][0]['path']);
});

it('reuses only explicitly verified identity files for the same agent and client with consent', function (): void {
    $slug = 'itr-filing';
    $service = workflowService($slug);
    $match = ['pan_number' => 'ABCDE1234F', 'mobile' => '9999999999'];
    $case = Application::factory()->create(['agent_id' => $this->agent->id, 'service_id' => $service->id, 'form_data' => $match + ['last_name' => 'Example']]);
    $proof = $case->addMedia(UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\n%%EOF"))->withCustomProperties(['field_name' => 'pan'])->toMediaCollection('pan', 'private');
    $identity = app(ClientIdentity::class);
    $input = $match + ['reuse' => ['pan' => $proof->id], 'reuse_consent' => '1'];
    expect(fn () => $identity->copies($this->agent, $slug, $input))->toThrow(ValidationException::class);
    $proof->setCustomProperty('verified_by', 1)->save();
    $this->postJson(route('services.returning-client'), $match)->assertJsonPath('verified.pan', $proof->id);
    foreach ([['mobile' => '8888888888'], ['pan_number' => 'ZZZZZ9999A'], ['reuse_consent' => '0'], ['reuse' => ['bank_statement' => $proof->id]]] as $bad) {
        expect(fn () => $identity->copies($this->agent, $slug, array_replace($input, $bad)))->toThrow(ValidationException::class);
    }
    expect(fn () => $identity->copies(User::factory()->create(), $slug, $input))->toThrow(ValidationException::class);
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()->andReturn(['success' => true, 'amount' => 60000, 'currency' => 'INR', 'order_id' => 'order_copy']);
    $this->post(route('applications.store', $slug), workflowPayload($slug) + $input + ['draft_id' => (string) Str::uuid()])->assertSessionHasNoErrors();
    $copy = Application::latest('id')->first()->getFirstMedia('pan');
    expect($copy->id)->not->toBe($proof->id)->and(is_file($proof->getPath()))->toBeTrue();
});

it('restricts review, archives corrections and produces private exports without another order', function (): void {
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $service = workflowService('itr-filing');
    $operator = User::factory()->create(['role' => 'TEAM', 'is_active' => true]);
    $other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $case = Application::factory()->create(['service_id' => $service->id, 'agent_id' => $this->agent->id, 'assigned_to' => $operator->id,
        'form_data' => ['last_name' => 'Sample', 'it_password' => 'secret-string'], 'status' => 'IN_PROGRESS', 'payment_status' => 'PAID', 'expected_amount_paise' => 30000]);
    $file = $case->addMedia(UploadedFile::fake()->createWithContent('example.pdf', "%PDF-1.4\n%%EOF"))
        ->withCustomProperties(['field_name' => 'pan', 'label' => 'PAN card'])->toMediaCollection('pan', 'private');
    $url = route('application.files.update', [$case, $file->id]);
    $zip = route('application.files.export', [$case, 'zip']);
    $this->actingAs($other)->get($zip)->assertForbidden();
    $this->post($url, ['operation' => 'verify'])->assertForbidden();
    $this->actingAs($operator)->post($url, ['operation' => 'verify'])->assertSessionHasNoErrors();
    expect($file->refresh()->getCustomProperty('verified_by'))->toBe($operator->id);
    $this->post($url, ['operation' => 'request', 'reason' => 'Unreadable PAN'])->assertSessionHasNoErrors();
    expect($case->refresh()->status)->toBe(ApplicationStatus::DOCUMENTS_REQUIRED);
    $this->actingAs($other)->post($url, ['operation' => 'replace'])->assertForbidden();
    $this->actingAs($this->agent)->get(route('agent.applications.show', $case))->assertOk()->assertSeeText('Unreadable PAN')->assertDontSee('secret-string');
    $this->post($url, ['operation' => 'replace', 'replacement' => UploadedFile::fake()->create('bad.txt', 1)])->assertSessionHasErrors('replacement');
    $this->post($url, ['operation' => 'replace', 'replacement' => UploadedFile::fake()->createWithContent('corrected.pdf', "%PDF-1.4\n%%EOF")])->assertSessionHasNoErrors();
    expect($case->refresh()->status)->toBe(ApplicationStatus::UNDER_REVIEW)->and($case->payment_status)->toBe(PaymentStatus::PAID)
        ->and((int) $case->expected_amount_paise)->toBe(30000)->and($file->refresh()->getCustomProperty('superseded_by'))->toBeTruthy();
    $this->get(route('agent.documents.download', $file->id))->assertForbidden();
    $handoff = EasyTaxToolBridge::buildSignedUrl('balance-sheet', $case->fresh('media'));
    parse_str(parse_url($handoff, PHP_URL_QUERY), $params);
    $replacement = $case->fresh('media')->media->find($file->getCustomProperty('superseded_by'));
    expect($params['doc_name'])->toBe($replacement->file_name)
        ->and(parse_url($params['doc_url'], PHP_URL_PATH))->toBe('/api/v1/bridge/document/'.$replacement->id);
    $response = $this->get($zip)->assertOk();
    $archive = new ZipArchive;
    $path = $response->getFile()->getPathname();
    $archive->open($path);
    expect($archive->numFiles)->toBe(2)->and($archive->getFromIndex(0))->toStartWith('%PDF');
    $archive->close();
    unlink($path);
    $this->actingAs($operator)->get(route('application.files.export', [$case, 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    Notification::assertSentTo($this->agent, DocumentCorrection::class);
});

it('charges the exact configured UAT amount after commission without reseeding the service', function (string $slug, array $input, int $price, int $commission): void {
    $service = Service::where('slug', $slug)->where('active', true)->firstOrFail();
    $paise = ($price - $commission) * 100;
    $payload = workflowPayload($slug, $input) + ['draft_id' => (string) Str::uuid()];
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->withArgs(fn (string $receipt, int $amount, array $notes): bool => $amount === $paise)
        ->andReturn(['success' => true, 'amount' => $paise, 'currency' => 'INR', 'order_id' => 'order_'.Str::random(6)]);
    $this->post(route('applications.store', $slug), $payload)->assertSessionHasNoErrors()->assertSessionHas('razorpay_order.amount', $paise);
    $case = Application::where('agent_id', $this->agent->id)->sole();
    expect((int) $case->amount)->toBe($price)->and((int) $case->commission_amount)->toBe($commission);
})->with([
    ['section-8-company', [], 15999, 1000], ['fpo-registration', [], 24999, 1500], ['ngo-trust-registration', [], 17999, 1000],
    ['private-limited-company-registration', [], 17999, 3000], ['partnership-firm-registration', [], 2100, 600],
    ['opc-registration', [], 11999, 2000], ['llp-registration', [], 11999, 2000], ['msme-udyam-registration', [], 250, 0],
    ['trademark-registration', [], 7000, 500], ['gst-registration', [], 800, 100],
    ['itr-filing', [], 350, 50], ['itr-filing', ['has_business' => 'yes', 'turnover' => 'less_than_20l'], 350, 50],
    ['itr-filing', ['has_business' => 'yes', 'turnover' => 'more_than_20l'], 1770, 1200],
    ['itr-filing', ['has_business' => 'yes', 'turnover' => 'more_than_20l', 'has_capital_gains' => 'yes'], 3540, 2400],
    ['gst-annual-package', ['monthly_bill_count' => '14'], 3000, 600],
    ['gst-annual-package', ['monthly_bill_count' => '15', 'frequency_of_return' => 'quarterly', 'starting_quarter' => 'q2'], 6000, 1000],
    ...array_map(static function (array $row): array {
        [$range,$frequency,$price,$commission] = $row;
        $input = ['annual_turnover_range' => $range, 'frequency_of_return' => $frequency, 'gst_type' => in_array($range, ['with_turnover', 'nil_turnover']) ? 'composition' : 'regular'];
        if ($frequency === 'quarterly') {
            $input['quarter'] = 'q1';
        }

        return ['gst-return-filing', $input, $price, $commission];
    }, [
        ['nil', 'monthly', 399, 100], ['nil', 'quarterly', 499, 100], ['nil', 'annual', 499, 100],
        ['upto_35', 'monthly', 1990, 397], ['upto_35', 'quarterly', 9450, 1884], ['upto_35', 'annual', 1990, 397],
        ['above_35', 'monthly', 2990, 596], ['above_35', 'quarterly', 2990, 596], ['above_35', 'annual', 2990, 596],
        ['nil_turnover', 'quarterly', 499, 100], ['nil_turnover', 'annual_gstr4', 499, 100],
        ['with_turnover', 'quarterly', 890, 177], ['with_turnover', 'annual_gstr4', 890, 177],
    ]),
])->skip(! getenv('UAT_CATALOG_TESTS'), 'Requires the isolated UAT catalog snapshot.');

it('keeps autosaves separate from checkout and still limits payment confirmations', function (): void {
    $slug = 'itr-filing';
    workflowService($slug);
    $draft = ['draft_id' => (string) Str::uuid(), 'values' => '{"first_name":"Nisha"}'];

    for ($save = 0; $save < 16; $save++) {
        $this->postJson(route('services.draft.store', $slug), $draft)->assertNoContent();
    }

    for ($attempt = 0; $attempt < 15; $attempt++) {
        $this->postJson(route('payment.success'))->assertUnprocessable()->assertJsonValidationErrors('razorpay_signature');
    }

    $this->postJson(route('payment.success'))->assertTooManyRequests();
    $this->postJson(route('services.draft.store', $slug), $draft)->assertNoContent();
});

it('never converts an ITR turnover band into a rupee amount in a balance sheet link', function (string $turnover, ?string $expected): void {
    $case = Application::factory()->create([
        'agent_id' => $this->agent->id,
        'service_id' => workflowService('itr-filing')->id,
        'form_data' => ['turnover' => $turnover],
    ]);
    $handoff = EasyTaxToolBridge::buildSignedUrl('balance-sheet', $case);
    parse_str(parse_url($handoff, PHP_URL_QUERY), $params);
    expect($params['turnover'] ?? null)->toBe($expected);
})->with([['more_than_20l', null], ['less_than_20l', null], ['28,40,000', '2840000']]);

it('preserves the autofill opt-out on resume without remembering consent or portal credentials', function (): void {
    $slug = workflowService('itr-filing')->slug;
    $id = (string) Str::uuid();
    $this->postJson(route('services.draft.store', $slug), ['draft_id' => $id, 'values' => ['skip_history' => '1', 'reuse_consent' => '1', 'it_password' => 'do-not-restore']])->assertNoContent();
    $this->post(route('services.draft.resume', $slug), ['draft_id' => $id])->assertRedirect();
    $this->get(route('services.show', $slug))->assertOk()->assertSee('name="skip_history" value="1" checked', false)->assertDontSee('do-not-restore');
    expect(app(AgentFormDrafts::class)->read($this->agent->id, $slug, $id))->toBe(['skip_history' => '1']);
});

it('rejects document exports and corrections for inactive accounts and disabled agencies', function (): void {
    $agency = User::factory()->create(['role' => 'AGENT', 'is_active' => false]);
    $child = User::factory()->create(['role' => 'AGENT', 'parent_id' => $agency->id, 'is_active' => true]);
    $case = Application::factory()->create(['agent_id' => $agency->id, 'sub_agent_id' => $child->id]);
    $export = route('application.files.export', [$case, 'pdf']);
    $this->actingAs($child)->get($export)->assertForbidden();
    $this->post(route('application.files.update', [$case, 1]), ['operation' => 'replace'])->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'is_active' => false]))->get($export)->assertForbidden();
    $case->update(['sub_agent_id' => null]);
    $this->actingAs($agency)->get($export)->assertForbidden();
});

it('keeps the original draft and rolls back a partially copied application before any order', function (): void {
    $slug = workflowService('itr-filing')->slug;
    $id = (string) Str::uuid();
    $this->postJson(route('services.draft.store', $slug), ['draft_id' => $id, 'values' => ['first_name' => 'Nisha']])->assertNoContent();
    $this->mock(RazorpayService::class)->shouldNotReceive('createOrder');
    $this->mock(ApplicationDocumentService::class)->shouldReceive('handleUploads')->once()
        ->andReturnUsing(function (Application $case): never {
            $case->addMedia(UploadedFile::fake()->createWithContent('partial.pdf', "%PDF-1.4\n%%EOF"))->toMediaCollection('pan', 'private');
            throw new RuntimeException('Simulated private storage failure');
        });
    $this->post(route('applications.store', $slug), workflowPayload($slug) + ['draft_id' => $id])->assertSessionHas('error');
    expect(Application::withTrashed()->where('agent_id', $this->agent->id)->count())->toBe(0)
        ->and(Storage::disk('private')->allFiles())->toBeEmpty()
        ->and(app(AgentFormDrafts::class)->read($this->agent->id, $slug, $id))->toBe(['first_name' => 'Nisha']);
});

it('returns only a match flag until the agent explicitly requests client data', function (string $slug): void {
    $service = Service::firstWhere('slug', $slug) ?? Service::factory()->create(['slug' => $slug, 'active' => true]);
    $url = route('services.client-match', $slug);
    $identity = ['pan_number' => 'ABCDE1234F', 'mobile' => '9000001234', 'gst_number' => '08ABCDE1234F1ZA'];
    $values = $identity + ['email' => 'returning@example.test', 'bank_account_number' => '0000012345', 'it_password' => 'test-only'];
    $case = Application::factory()->create([
        'agent_id' => $this->agent->id, 'service_id' => $service->id, 'form_data' => $values,
    ]);
    $this->postJson($url, $identity)->assertOk()->assertExactJson(['matched' => true]);
    $this->postJson($url, ['mobile' => '9000004321'] + $identity)->assertExactJson(['matched' => false]);
    if (in_array($slug, ['gst-return-filing', 'gst-annual-package'], true)) {
        $this->postJson($url, ['gst_number' => '08ABCDE1234F1ZB'] + $identity)->assertExactJson(['matched' => false]);
        $this->postJson($url, ['gst_number' => ''] + $identity)->assertUnprocessable();
    }
    $this->postJson(route('services.previous-client', $slug), $identity)->assertJsonPath('client.email', $values['email'])->assertJsonMissingPath('client.it_password');
    $other = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $this->actingAs($other)->postJson($url, $identity)->assertExactJson(['matched' => false]);
    $case->update(['form_data' => $values + ['_skip_history' => true]]);
    $this->actingAs($this->agent)->postJson($url, $identity)->assertExactJson(['matched' => false]);
})->with(['itr-filing', 'gst-registration', 'gst-return-filing', 'gst-annual-package', 'msme-udyam-registration']);

it('recovers from cached misses and temporary postal and IFSC outages without caching errors', function (): void {
    cache()->put('itr_lookup_pincode_302017', ['found' => false], now()->addDay());
    Http::fake([
        'api.postalpincode.in/*' => Http::sequence()->pushStatus(503)->push([
            ['Status' => 'Success', 'PostOffice' => [['State' => 'Rajasthan', 'District' => 'Jaipur']]],
        ]),
        'ifsc.razorpay.com/*' => Http::sequence()->pushStatus(404)->push(['BANK' => 'Test Bank', 'BRANCH' => 'Jaipur']),
    ]);
    $pin = route('services.lookup.pincode', '302017');
    $ifsc = route('services.lookup.ifsc', 'sbin0001234');
    $this->getJson($pin)->assertJsonPath('city', 'Jaipur');
    $this->getJson($pin)->assertJsonPath('state_slug', 'rajasthan');
    $this->getJson($ifsc)->assertJsonPath('found', false);
    $this->getJson($ifsc)->assertJsonPath('display', 'Test Bank (Jaipur)');
    $this->getJson($ifsc)->assertJsonPath('found', true);
    Http::assertSentCount(4);
});

it('preserves a one-use coupon on document failure and counts exactly one successful retry', function (bool $separate): void {
    $code = 'RETRY'.strtoupper(Str::random(10));
    $db = DB::connection();
    if ($separate) {
        if (! getenv('UAT_COUPON_TEST_DATABASE')) {
            $this->markTestSkipped('Requires an isolated second coupon database.');
        }
        expect($db->getDatabaseName())->toBe('et_price_test')
            ->and(getenv('UAT_COUPON_TEST_DATABASE'))->toBe('et_coupon_test')
            ->and($db->getConfig('unix_socket'))->toBe(getenv('JOURNEY_DIR').'/db.sock');
        config(['database.connections.master_connection' => array_replace($db->getConfig(), ['database' => 'et_coupon_test'])]);
        DB::purge('master_connection');
        $db = DB::connection('master_connection');
        expect($db->getDatabaseName())->toBe('et_coupon_test');
    }
    $slug = workflowService('itr-filing')->slug;
    $id = $db->table('coupons')->insertGetId(['code' => $code, 'bonus_amount' => 25, 'global_max_uses' => 1]);
    try {
        $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
            ->withArgs(fn (string $receipt, int $amount): bool => $amount === 57500)
            ->andReturn(['success' => true, 'amount' => 57500, 'currency' => 'INR', 'order_id' => 'order_'.$code]);
        $payload = workflowPayload($slug) + ['draft_id' => (string) Str::uuid(), 'applied_coupon' => $code];
        $this->mock(ApplicationDocumentService::class)->shouldReceive('handleUploads')->once()
            ->andThrow(new RuntimeException('Private storage unavailable'));
        $url = route('applications.store', $slug);
        $this->post($url, $payload)->assertSessionHas('error');
        expect(Application::where('agent_id', $this->agent->id)->count())->toBe(0)
            ->and($db->table('coupons')->where('id', $id)->value('total_used'))->toBe(0);
        $this->postJson(route('agent.validate_coupon'), ['code' => $code, 'service_slug' => $slug])
            ->assertOk()->assertJson(['valid' => true]);
        app()->forgetInstance(ApplicationDocumentService::class);
        $this->post($url, $payload)->assertSessionHas('razorpay_order.amount', 57500);
        $this->post($url, $payload)->assertSessionHas('success');
        expect($db->table('coupons')->where('id', $id)->value('total_used'))->toBe(1);
        $this->postJson(route('agent.validate_coupon'), ['code' => $code, 'service_slug' => $slug])
            ->assertOk()->assertJson(['valid' => false]);
    } finally {
        if ($separate) {
            $db->table('coupons')->where('id', $id)->delete();
        }
    }
})->with(['same database' => false, 'separate master database' => true]);

it('matches the ITR fee summary and submit button to the order through every agent tier', function (string $tier, bool $promo, bool $gains, int $paise, int $margin): void {
    $slug = 'itr-filing';
    $service = Service::firstWhere('slug', $slug);
    $root = $this->agent;
    AgentLineageService::assignRoot($root);
    $parent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $leaf = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    AgentLineageService::assignParent($parent, $root);
    AgentLineageService::assignParent($leaf, $parent);
    SubAgentServicePricing::create([
        'parent_agent_id' => $root->id, 'sub_agent_id' => $tier === 'agency' ? null : $parent->id,
        'service_id' => $service->id, 'price' => 350, 'commission' => 25,
    ]);
    if ($tier === 'explicit') {
        SubAgentServicePricing::create([
            'parent_agent_id' => $parent->id, 'sub_agent_id' => $leaf->id,
            'service_id' => $service->id, 'price' => 350, 'commission' => 10,
        ]);
    }
    $owner = match ($tier) {
        'root' => $root, 'direct' => $parent, default => $leaf,
    };
    $page = $this->actingAs($owner)->get(route('services.show', $slug))->assertOk();
    $payload = workflowPayload($slug, ['has_salary' => 'yes', 'has_business' => 'no', 'has_capital_gains' => $gains ? 'yes' : 'no'])
        + ['draft_id' => (string) Str::uuid()];
    if ($promo) {
        DB::table('coupons')->insert(['code' => 'TIERBONUS', 'bonus_amount' => 10]);
        $payload['applied_coupon'] = 'TIERBONUS';
    }
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->withArgs(fn (string $receipt, int $amount): bool => $amount === $paise)
        ->andReturn(['success' => true, 'amount' => $paise, 'currency' => 'INR', 'order_id' => 'order_tier']);
    $this->post(route('applications.store', $slug), $payload)->assertSessionHasNoErrors()->assertSessionHas('razorpay_order.amount', $paise);
    $case = Application::where('agent_id', $owner->effectiveParentId())->sole();
    expect((int) $case->expected_amount_paise)->toBe($paise)
        ->and((int) $case->parent_margin)->toBe($margin)
        ->and((int) $case->amount)->toBe($gains ? 3540 : 350)
        ->and((int) $case->commission_amount)->toBe(($gains ? 2400 : 50) + ($promo ? 10 : 0));

    $process = new Process(['node', __DIR__.'/agent-forms.cjs'], base_path());
    $process->setInput(json_encode([$slug => [
        'agent' => $page->getContent(), 'orderPaise' => $paise, 'promo' => $promo, 'gains' => $gains,
    ]], JSON_THROW_ON_ERROR))->setTimeout(25)->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
})->with([
    ['root', false, false, 30000, 0],
    ['direct', false, false, 32500, 25],
    ['inherited', false, false, 32500, 25],
    ['explicit', false, false, 34000, 40],
    ['agency', true, false, 32500, 35],
    ['inherited', true, true, 113000, 0],
])->skip(! getenv('AGENT_BROWSER_PATH') || ! getenv('UAT_CATALOG_TESTS'), 'Requires Chromium and the isolated service catalog.');

it('requires a single customer decision before GST checkout', function (): void {
    workflowService('gst-registration');
    $payload = workflowPayload('gst-registration');
    $this->get(route('services.show', 'gst-registration'))->assertOk()
        ->assertSeeText('Want a GST filing reminder on WhatsApp?')
        ->assertSeeText('Yes, remind me')->assertSeeText('No thanks')
        ->assertDontSeeText('Ask the customer if EasyTax');
    unset($payload['gst_reminder_choice']);
    $this->post(route('applications.store', 'gst-registration'), $payload)->assertSessionHasErrors('gst_reminder_choice');
    $this->post(route('applications.store', 'gst-registration'), $payload + ['gst_reminder_choice' => ['yes', 'no']])->assertSessionHasErrors('gst_reminder_choice');
    $this->assertDatabaseMissing('applications', ['agent_id' => $this->agent->id]);
});

it('automatically schedules only opted in GST customers after completion', function (string $choice): void {
    $slug = 'gst-registration';
    workflowService($slug);
    $this->mock(RazorpayService::class)->shouldReceive('createOrder')->once()
        ->andReturn(['success' => true, 'amount' => 60000, 'currency' => 'INR', 'order_id' => 'order_consent']);
    $payload = workflowPayload($slug, ['gst_reminder_choice' => [$choice], 'mobile' => '9999999999']);
    $this->post(route('applications.store', $slug), $payload)->assertSessionHasNoErrors();
    $case = Application::where('agent_id', $this->agent->id)->sole();
    expect($case->gst_whatsapp_consent['granted'])->toBe($choice === 'yes')
        ->and($case->gst_whatsapp_consent['recorded_by'])->toBe($this->agent->id)
        ->and($case->form_data)->not->toHaveKey('gst_reminder_choice');
    $this->assertDatabaseMissing('gst_reminders', ['application_id' => $case->id]);
    $case->markAsCompleted();
    if ($choice === 'no') {
        $this->assertDatabaseMissing('gst_reminders', ['application_id' => $case->id]);
    } else {
        $this->assertDatabaseHas('gst_reminders', ['application_id' => $case->id, 'status' => 'scheduled', 'consented_phone' => '919999999999', 'confirmed_by' => $this->agent->id, 'due_at' => $case->completed_at->copy()->addDays(10)]);
    }
})->with(['yes', 'no']);
