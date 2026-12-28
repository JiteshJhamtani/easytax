<?php

use App\Models\User;
use App\Services\FormSchema;
use App\Services\FormValidator;
use App\Services\ServicePreview;
use App\Services\SidebarBadgeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->admin = User::factory()->make(['role' => 'ADMIN', 'id' => 1]);
    $this->mock(SidebarBadgeService::class)->shouldReceive('getAllBadgesForSidebar')->andReturn([]);
});

it('restricts both draft endpoints to the admin area', function (): void {
    $this->actingAs(User::factory()->make(['role' => 'AGENT']));
    $this->get(route('admin.services.preview', 'iec-application'))->assertForbidden();
    $this->postJson(route('admin.services.preview.estimate', 'iec-application'))->assertForbidden();

    $this->actingAs($this->admin);
    $this->get(route('admin.services.preview', 'itr-filing'))->assertNotFound();
    $this->postJson(route('admin.services.preview.estimate', 'gst-registration'))->assertNotFound();
    $this->get(route('admin.services.index'))->assertOk()->assertSee('Preview new services');
});

it('renders every draft using an isolated schema accepted by the existing builder', function (): void {
    Storage::fake('private');
    $this->actingAs($this->admin);
    $preview = app(ServicePreview::class);
    $baseline = config('service_forms');
    expect(config('service_previews'))->toHaveCount(35);
    foreach (config('service_previews') as $slug => $definition) {
        $schema = $preview->schema($slug);
        expect($baseline)->not->toHaveKey($slug);
        $this->get(route('admin.services.preview', $slug))->assertOk()
            ->assertSee($definition['name'])->assertSee('35 service templates')
            ->assertSee('preview-schema')->assertDontSee('services.store');
        app(FormSchema::class)->create($slug, $schema);
        expect($schema['documents'])->not->toBeEmpty();
        foreach ($definition['sources'] as $source) {
            expect($source)->toStartWith('https://');
        }
    }
    expect(config('service_forms'))->toBe($baseline);
});

it('validates the IEC pilot documents only when the related work is requested', function (): void {
    $slug = 'iec-application';
    config(["service_forms.$slug" => app(ServicePreview::class)->schema($slug)]);
    $validator = app(FormValidator::class);
    $inputs = [
        'applicant_name' => 'Example exporter', 'contact_person' => 'Example', 'contact_phone' => '+91 9900000000',
        'request' => 'application', 'existing' => 'no', 'entity' => 'Company', 'pan_number' => 'ABCDE1234F',
        'address' => 'Jaipur', 'signatory' => 'Example', 'bank' => 'Example bank', 'ifsc_code' => 'ABCD0123456',
        'account_number' => '0012345678', 'account_holder' => 'Example exporter', 'branch_count' => 0, 'port' => 'Stale value', 'gstin' => 'Stale value',
        'documents' => [
            'constitution' => [UploadedFile::fake()->create('constitution.pdf', 50)],
            'address_proof' => [UploadedFile::fake()->create('proof.pdf', 50)],
            'bank_proof' => [UploadedFile::fake()->create('bank.pdf', 50)],
        ],
    ];
    expect($validator->validate($slug, $inputs))->not->toHaveKeys(['port', 'gstin']);
    $inputs['request'] = 'export';
    expect(fn () => $validator->validate($slug, $inputs))->toThrow(ValidationException::class);
    $inputs['documents']['port_details'] = [UploadedFile::fake()->create('port.pdf', 50)];
    expect($validator->validate($slug, $inputs))->toHaveKeys(['port', 'gstin']);
});

it('covers all 102 draft rates and fails closed for unpriced or exceptional cases', function (): void {
    $preview = app(ServicePreview::class);
    $total = 0;
    foreach (config('service_previews') as $slug => $service) {
        if (! isset($service['driver'])) {
            expect($slug)->toBe('section-8-closure')
                ->and($preview->estimate($slug, [])['fee'])->toBeNull();

            continue;
        }

        $driver = $service['driver'];
        $answers = $service['requires'] ?? [];
        expect($preview->estimate($slug, [])['status'])->toBe('from');
        foreach ($answers as $key => $expected) {
            foreach ($service['pricing'][$key]['options'] as $choice => $label) {
                if ($choice !== $expected) {
                    expect($preview->estimate($slug, [$key => $choice])['fee'])->toBeNull();
                }
            }
        }
        if (isset($service['bands'])) {
            $minimum = $service['pricing'][$driver]['minimum'];
            foreach ($service['bands'] as $band) {
                foreach ([$minimum, $band['through'] ?? $minimum + 1] as $value) {
                    expect($preview->estimate($slug, [$driver => $value] + $answers)['fee'])->toBe($band['fee']);
                }
                $minimum = $band['through'] + 1;
                $total++;
            }
        } else {
            foreach ($service['pricing'][$driver]['options'] as $choice => $label) {
                $estimate = $preview->estimate($slug, [$driver => $choice] + $answers);
                expect($estimate['fee'])->toBe($service['fees'][$choice])->toBeGreaterThan(1)
                    ->and($estimate['status'])->toBe('estimate');
                $total++;
            }
        }
    }
    expect($total)->toBe(102);
});

it('calculates turnover and payee boundaries on the server', function (string $slug, array $answers, ?int $fee): void {
    $this->actingAs($this->admin)->postJson(route('admin.services.preview.estimate', $slug), [
        'answers' => $answers, 'fee' => 1,
    ])->assertOk()->assertJsonPath('fee', $fee);
})->with([
    ['food-licence', ['turnover' => 15000000, 'operation' => 'ordinary'], 999],
    ['food-licence', ['turnover' => 15000001, 'operation' => 'ordinary'], 2999],
    ['food-licence', ['turnover' => 500000000, 'operation' => 'ordinary'], 2999],
    ['food-licence', ['turnover' => 500000001, 'operation' => 'ordinary'], 6999],
    ['food-licence', ['turnover' => 2000, 'operation' => 'special'], null],
    ['tds-statements', ['payees' => 25, 'statement' => 'resident', 'filing' => 'original'], 999],
    ['tds-statements', ['payees' => 26, 'statement' => 'resident', 'filing' => 'original'], 2499],
    ['tds-statements', ['payees' => 101, 'statement' => 'resident', 'filing' => 'original'], 7499],
    ['tds-statements', ['payees' => 100, 'statement' => 'resident', 'filing' => 'correction'], null],
    ['ngo-audit', ['receipts' => 100, 'complexity' => 'ordinary'], 3999],
    ['section-8-closure', [], null],
]);

it('rejects unrecognised or invalid pricing answers', function (array $answers): void {
    $this->actingAs($this->admin)->postJson(route('admin.services.preview.estimate', 'tds-statements'), [
        'answers' => $answers,
    ])->assertUnprocessable();
})->with([
    [['payees' => 0]], [['payees' => -1]], [['payees' => 3.5]], [['payees' => 'wrong']],
    [['statement' => 'invalid']], [['payees' => 2, 'price' => 1]], [['tan' => '123']],
]);

it('shows conditional documents and recalculates without transmitting contact or upload data', function (): void {
    $this->actingAs($this->admin);
    $pages = [];
    foreach (array_keys(config('service_previews')) as $slug) {
        $pages[$slug] = $this->get(route('admin.services.preview', $slug))->assertOk()->getContent();
    }
    $process = new Process(['node', __DIR__.'/service-preview.cjs'], base_path());
    $process->setInput(json_encode($pages, JSON_THROW_ON_ERROR))->setTimeout(45)->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
})->skip(! getenv('AGENT_BROWSER_PATH'), 'Requires local Playwright and AGENT_BROWSER_PATH.');
