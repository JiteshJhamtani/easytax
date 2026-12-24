<?php

use App\Models\Service;
use App\Models\User;
use App\Services\FormSchema;
use App\Services\FormValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Storage::fake('private');
});

it('round trips the service schema without changing catalog or matrix amounts', function (string $slug): void {
    $builder = app(FormSchema::class);
    $service = Service::firstWhere('slug', $slug);
    $prices = fn () => [$service?->fresh()?->getAttributes(), $service?->pricingRules()->get()->toArray()];
    $before = $prices();
    $schema = config("service_forms.$slug");
    $draft = $schema;
    $draft['documents'][0]['label'] = 'Edited';
    $builder->save($slug, 'draft', $draft, 'initial');
    expect($builder->state($slug))->not->toHaveKey('published');
    $builder->save($slug, 'publish', $draft, $builder->state($slug)['revision']);
    $state = $builder->state($slug);
    expect($state['published'])->toEqual($draft);
    $builder->save($slug, 'restore', ['version' => array_key_first($state['history'])], $state['revision']);
    expect($builder->state($slug)['published'])->toEqual($schema)->and($prices())->toEqual($before);
})->with(['itr-filing', 'gst-registration', 'gst-return-filing', 'gst-annual-package', 'llp-registration', 'opc-registration', 'private-limited-company-registration', 'ngo-trust-registration', 'section-8-company', 'partnership-firm-registration', 'fpo-registration', 'msme-udyam-registration', 'trademark-registration']);

it('prevents system key removal even when a price is posted', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'ADMIN']));
    $service = Service::firstWhere('slug', 'itr-filing') ?? Service::factory()->create(['slug' => 'itr-filing']);
    $schema = config('service_forms.itr-filing');
    array_shift($schema['sections']['personal_details']['fields']);
    $this->post(route('admin.services.form', $service), ['operation' => 'publish', 'revision' => 'initial', 'form_schema' => json_encode($schema), 'price' => 1])->assertSessionHasErrors('form_schema');
    expect($service->fresh()->price)->toEqual($service->price);
});

it('validates conditional files, counts, extensions and sizes', function (): void {
    config(['service_forms.sample' => ['sections' => [['fields' => [['name' => 'flag', 'label' => 'Flag', 'type' => 'text', 'required' => true]]]], 'documents' => [
        ['name' => 'proof', 'label' => 'Proof', 'required' => true, 'mimes' => ['pdf'], 'when_field' => 'flag', 'when_values' => ['yes'], 'max_files' => 2],
    ]]]);
    $check = fn (string $flag, array $docs) => app(FormValidator::class)->validate('sample', ['flag' => $flag, 'documents' => $docs]);
    $file = UploadedFile::fake()->create('example.pdf', 5120);
    expect($check('no', []))->toBe(['flag' => 'no'])->and($check('yes', ['proof' => [$file, $file]]))->toBe(['flag' => 'yes']);
    foreach ([[], ['proof' => [$file, $file, $file]], ['proof' => [UploadedFile::fake()->create('big.pdf', 5121)]], ['proof' => [UploadedFile::fake()->create('bad.txt', 12, 'application/pdf')]], ['unknown' => $file]] as $invalid) {
        expect(fn () => $check('yes', $invalid))->toThrow(ValidationException::class);
    }
    expect(fn () => $check('no', ['proof' => [$file]]))->toThrow(ValidationException::class);
});

it('uses the latest required checkbox for builder fields and rejects stale revisions', function (): void {
    $builder = app(FormSchema::class);
    $schema = ['sections' => ['client' => ['label' => 'Client', 'fields' => [
        ['name' => 'reference', 'type' => 'text', 'label' => 'Reference', 'required' => true, 'validation' => 'required|string|max:6'],
    ]]], 'documents' => []];
    config(['service_forms.example' => $schema]);
    $schema['sections']['client']['fields'][0]['required'] = false;
    $builder->save('example', 'publish', $schema, 'initial');
    config(['service_forms.example' => $builder->state('example')['published']]);
    expect(app(FormValidator::class)->validate('example', []))->toBeEmpty();
    expect(fn () => app(FormValidator::class)->validate('example', ['reference' => 'toolong']))->toThrow(ValidationException::class)
        ->and(fn () => $builder->save('example', 'publish', $schema, 'initial'))->toThrow(ValidationException::class);
});

it('adapts the retained legacy file without dropping site specific sections or documents', function (): void {
    $legacy = require config_path('service_forms.php');
    $original = $legacy['itr-filing'];
    $original['sections']['custom'] = ['label' => 'Extra', 'fields' => [['name' => 'reference_no', 'type' => 'text', 'label' => 'Ref', 'required' => false]]];
    $original['documents'][] = ['name' => 'extra_proof', 'required' => true, 'label' => 'Proof', 'mimes' => ['pdf']];
    $builder = app(FormSchema::class);
    $resolved = $builder->intake('itr-filing', $original);
    $fields = collect($resolved['sections'])->pluck('fields')->collapse()->pluck('name')->all();
    expect($fields)->toContain('first_name', 'last_name', 'reference_no')->not->toContain('applicant_name', 'itr_year_2', 'itr_year_3')
        ->and($resolved['documents'])->toContain($original['documents'][array_key_last($original['documents'])])
        ->and($builder->intake('itr-filing', $resolved))->toBe($resolved)
        ->and($builder->intake('site-only', $original))->toBe($original)
        ->and(collect(config('service_forms.gst-annual-package.sections'))->pluck('fields')->collapse()->pluck('name')->all())->toContain('monthly_bill_count');
});

it('combines visibility and required conditions and enforces the configured document ceiling', function (): void {
    $conditions = [['field' => 'first_flag', 'values' => ['yes']], ['field' => 'second_flag', 'values' => ['yes']]];
    $schema = ['sections' => ['client' => ['label' => 'Client', 'fields' => [
        ['name' => 'first_flag', 'type' => 'text', 'label' => 'First', 'required' => true],
        ['name' => 'second_flag', 'type' => 'text', 'label' => 'Second', 'required' => true],
        ['name' => 'details', 'type' => 'text', 'label' => 'Details', 'required' => false, 'width' => 'half', 'conditions' => $conditions, 'match' => 'any', 'required_when' => $conditions, 'required_match' => 'all'],
    ]]], 'documents' => [['name' => 'proof', 'mimes' => ['pdf'], 'label' => 'Proof', 'required' => false, 'max_mb' => 1, 'required_when' => $conditions, 'required_match' => 'any']]];
    config(['service_forms.sample' => $schema]);
    $builder = app(FormSchema::class);
    $builder->save('sample', 'publish', $schema, 'initial');
    $check = fn (array $data): array => app(FormValidator::class)->validate('sample', $data);
    $one = ['first_flag' => 'yes', 'second_flag' => 'no'];
    $both = ['first_flag' => 'yes', 'second_flag' => 'yes'];
    $proof = fn (int $kb): array => ['documents' => ['proof' => UploadedFile::fake()->create('example.pdf', $kb, 'application/pdf')]];
    expect($check(['first_flag' => 'no', 'second_flag' => 'no', 'details' => 'stale']))->not->toHaveKey('details')
        ->and(fn () => $check($one))->toThrow(ValidationException::class)
        ->and($check($one + $proof(1024)))->not->toHaveKey('details')
        ->and(fn () => $check($one + $proof(1025)))->toThrow(ValidationException::class)
        ->and(fn () => $check($both + $proof(1)))->toThrow(ValidationException::class)
        ->and($check($both + ['details' => 'ok'] + $proof(1))['details'])->toBe('ok');
    $schema['documents'][0]['max_mb'] = 6;
    expect(fn () => $builder->save('sample', 'publish', $schema, $builder->state('sample')['revision']))->toThrow(ValidationException::class);
    $schema['documents'][0]['max_mb'] = 1;
    $schema['sections']['client']['fields'][2]['conditions'][0]['field'] = 'details';
    expect(fn () => $builder->save('sample', 'publish', $schema, $builder->state('sample')['revision']))->toThrow(ValidationException::class);
});
