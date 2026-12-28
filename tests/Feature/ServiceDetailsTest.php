<?php

use App\Models\User;
use App\Services\FormSchema;
use App\Services\FormValidator;
use App\Services\ServiceCatalogue;
use App\Services\ServiceDetails;
use App\Services\ServicePreview;
use App\Services\ServiceRateCard;
use App\Services\SidebarBadgeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

it('adds details to every intake once without losing published forms', function (): void {
    $this->artisan('services:publish-standard --publish')->assertSuccessful();
    $cards = collect(app(ServiceRateCard::class)->published())->keyBy('slug');
    expect(config('service_details'))->toHaveCount(48);
    foreach (config('service_details') as $slug => $items) {
        $schema = $cards[$slug]['schema'] ?? config('service_forms.'.$slug) ?? app(ServicePreview::class)->schema($slug);
        $fields = collect($schema['sections'])->pluck('fields')->collapse()->pluck('name');
        expect($fields->duplicates()->all())->toBeEmpty();
        $names = $fields->merge(array_column($schema['documents'], 'name'))->all();
        expect(array_diff(array_keys($items), $names))->toBeEmpty();
    }
    $legacy = $cards['iec-application']['schema'];
    unset($legacy['sections']['delivery']);
    $upgraded = ServiceDetails::add('iec-application', $legacy);
    expect($upgraded)->toEqual($cards['iec-application']['schema'])
        ->and(ServiceDetails::add('iec-application', $upgraded))->toEqual($upgraded);
});

it('requires IEC account evidence and addresses only for additional branches', function (): void {
    $slug = 'catalog-iec-application';
    $schema = app(ServicePreview::class)->schema('iec-application');
    config(["service_forms.$slug" => $schema]);
    $validate = fn (array $data): array => app(FormValidator::class)->validate($slug, $data + rateCardApplication());
    expect($validate([])['account_number'])->toBe('0012345678')
        ->and(fn () => $validate(['branch_count' => 1]))->toThrow(ValidationException::class)
        ->and(fn () => $validate(['account_number' => 'abcdef']))->toThrow(ValidationException::class)
        ->and($validate(['branch_count' => 1, 'office_addresses' => 'Jaipur']))->toHaveKey('office_addresses');
});

it('requires supporting proof when selected work needs it', function (string $slug, string $key, string $source, string $answer): void {
    $document = collect(app(ServicePreview::class)->schema($slug)['documents'])->firstWhere('name', $key);
    expect(FormSchema::required($document, []))->toBeFalse()
        ->and(FormSchema::required($document, [$source => $answer]))->toBeTrue();
})->with([
    ['brn-rajasthan', 'authority', 'acting_for_applicant', 'yes'],
    ['ngo-tax-approvals', 'prior', 'prior_approval', 'yes'],
    ['startup-recognition', 'pitch', 'support', 'application'],
    ['shop-act', 'roster', 'work', 'records'],
]);

it('connects website choices to enabled services and preserves income choices on correction', function (): void {
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
    $this->actingAs(User::factory()->create(['role' => 'AGENT', 'is_active' => true]));
    $page = $this->get(route('services.index'))->assertOk()->assertSee('Choose a company type')
        ->assertSee('https://easytax.live/services/file-itr-yourself-diy')->assertSee('https://easytax.live/services/upload-form-16')
        ->assertSee(route('services.show', 'gst-return-filing'))->assertSee(route('services.show', 'opc-registration'));
    foreach (ServiceCatalogue::INCOME_PATHS as $key => [$name,$field]) {
        $url = route('services.show', ['slug' => 'itr-filing', 'income' => $key]);
        $page->assertSee($url, false);
        $form = $this->get($url)->assertOk();
        if ($field) {
            expect($form->getContent())->toMatch('/id="'.$field.'_yes"[^>]+checked/');
        }
    }
    $this->withSession(['_old_input' => ['has_salary' => 'no']])->get(route('services.show', ['slug' => 'itr-filing', 'income' => 'salary']))
        ->assertDontSee('One income source was preselected');
});

it('requires a TDS reconciliation note when amounts differ and keeps the quoted headcount separate', function (): void {
    $slug = 'catalog-tds-statements';
    config(["service_forms.$slug" => app(ServicePreview::class)->schema('tds-statements')]);
    $input = ['contact_phone' => '+919900000000', 'applicant_name' => 'Test', 'contact_person' => 'Test',
        'statement' => 'resident', 'filing' => 'original', 'statement_form' => '26q', 'quarter' => 'q1',
        'period' => '2026-27', 'tan' => 'ABCD12345E', 'payments' => 'Fees', 'payees' => '26',
        'deduction_total' => '200.00', 'challan_total' => '100.00', 'deduction_detail' => 'checked',
        'documents' => ['register' => [UploadedFile::fake()->create('register.pdf', 10)],
            'challans' => [UploadedFile::fake()->create('challans.pdf', 10)]]];
    $validator = app(FormValidator::class);
    expect(fn () => $validator->validate($slug, $input))->toThrow(ValidationException::class, 'Explain the difference')
        ->and($validator->validate($slug, ['allocation_note' => 'Pending credit'] + $input)['payees'])->toBe('26');
});

it('collects bank information only for the selected refund route', function (): void {
    $schema = app(ServicePreview::class)->schema('nri-return');
    $fields = collect($schema['sections'])->pluck('fields')->collapse()->keyBy('name');
    $bank = collect($schema['documents'])->firstWhere('name', 'bank_proof');
    foreach (['none', 'indian', 'foreign'] as $route) {
        $input = ['refund_account' => $route];
        expect(FormSchema::visible($fields['account_number'], $input))->toBe($route === 'indian')
            ->and(FormSchema::visible($fields['ifsc_code'], $input))->toBe($route === 'indian')
            ->and(FormSchema::visible($fields['foreign_bank'], $input))->toBe($route === 'foreign')
            ->and(FormSchema::visible($bank, $input))->toBe($route !== 'none');
    }
});
