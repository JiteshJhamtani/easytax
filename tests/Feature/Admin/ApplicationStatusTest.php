<?php

use App\Enums\ApplicationStatus;
use App\Models\Application;
use App\Models\Service;
use App\Models\User;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    $this->admin = User::factory()->create(['role' => 'ADMIN']);
    $this->application = Application::factory()->create(['status' => ApplicationStatus::SUBMITTED]);
});

it('allows admin to update application status to IN_PROGRESS', function () {
    actingAs($this->admin)
        ->patch(route('admin.applications.updateStatus', $this->application->id), [
            'status' => 'IN_PROGRESS',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($this->application->fresh()->status)->toBe(ApplicationStatus::IN_PROGRESS);
});

it('allows admin to update application status to COMPLETED', function () {
    actingAs($this->admin)
        ->patch(route('admin.applications.updateStatus', $this->application->id), [
            'status' => 'COMPLETED',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');
});

it('renders status action form with hidden status field and alert messages on show page', function () {
    actingAs($this->admin)
        ->get(route('admin.applications.show', $this->application->id))
        ->assertSuccessful()
        ->assertSee('id="adminAppStatusField"', false)
        ->assertSee('no-loader');
});

it('fails validation if status is missing or invalid', function () {
    actingAs($this->admin)
        ->patch(route('admin.applications.updateStatus', $this->application->id), [])
        ->assertSessionHasErrors(['status']);

    expect($this->application->fresh()->status)->toBe(ApplicationStatus::SUBMITTED);
});

it('renders E-Filing and OTP Verification options in admin application status filter dropdown', function () {
    actingAs($this->admin)
        ->get(route('admin.applications.index'))
        ->assertSuccessful()
        ->assertSee('<option value="E_FILING">E-Filing</option>', false)
        ->assertSee('<option value="OTP_VERIFICATION">OTP Verification</option>', false);
});

it('correctly filters applications by E_FILING in admin data endpoint', function () {
    $eFilingApp = Application::factory()->create([
        'status' => ApplicationStatus::E_FILING,
    ]);

    $inProgressApp = Application::factory()->create([
        'status' => ApplicationStatus::IN_PROGRESS,
    ]);

    actingAs($this->admin)
        ->getJson(route('admin.applications.data', ['status' => 'E_FILING']))
        ->assertSuccessful()
        ->assertJsonFragment(['id' => $eFilingApp->id])
        ->assertJsonMissing(['id' => $inProgressApp->id]);
});

it('renders E-Filing and OTP Verification options in agent application status filter dropdown', function () {
    $agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);

    actingAs($agent)
        ->get(route('agent.applications.index'))
        ->assertSuccessful()
        ->assertSee('<option value="E_FILING">E-Filing</option>', false)
        ->assertSee('<option value="OTP_VERIFICATION">OTP Verification</option>', false);
});

it('correctly filters applications by E_FILING in agent data endpoint', function () {
    $agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);

    $eFilingApp = Application::factory()->create([
        'agent_id' => $agent->id,
        'status' => ApplicationStatus::E_FILING,
    ]);

    $inProgressApp = Application::factory()->create([
        'agent_id' => $agent->id,
        'status' => ApplicationStatus::IN_PROGRESS,
    ]);

    actingAs($agent)
        ->getJson(route('agent.applications.data', ['status' => 'E_FILING']))
        ->assertSuccessful()
        ->assertJsonFragment(['id' => $eFilingApp->id])
        ->assertJsonMissing(['id' => $inProgressApp->id]);
});

it('renders admin and agent application show page without array to string conversion error for gst annual package with monthly filings', function () {
    $service = Service::firstOrCreate(
        ['slug' => 'gst-annual-package'],
        ['name' => 'GST Annual Package', 'price' => 3000, 'active' => true]
    );

    $agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);

    $gstApp = Application::factory()->create([
        'agent_id' => $agent->id,
        'service_id' => $service->id,
        'status' => ApplicationStatus::COMPLETED,
        'payment_status' => 'PAID',
        'form_data' => [
            'pan_number' => 'BITPK8269B',
            'contact_person' => 'AJAY KUMAR',
            'firm_name' => 'BHAGWATI TRADERS',
            'financial_year' => '2026-2027',
            'gst_monthly_filings' => [
                [
                    'month_key' => '2026-09',
                    'month_label' => 'September 2026',
                    'status' => 'PENDING',
                    'filed_at' => '2026-10-16',
                    'arn' => null,
                ],
                [
                    'month_key' => '2026-10',
                    'month_label' => 'October 2026',
                    'status' => 'PENDING',
                    'filed_at' => null,
                    'arn' => null,
                ],
            ],
            'tags_list' => ['Retail', 'Active'],
            'nested_metadata' => [
                'branch_code' => 'BR-01',
                'details' => ['tier' => 'gold'],
            ],
        ],
    ]);

    // Admin show page should render cleanly
    actingAs($this->admin)
        ->get(route('admin.applications.show', $gstApp->id))
        ->assertSuccessful()
        ->assertSee('BHAGWATI TRADERS')
        ->assertSee('Retail, Active')
        ->assertDontSee('ErrorException')
        ->assertDontSee('Array to string conversion');

    // Agent show page should also render cleanly
    actingAs($agent)
        ->get(route('agent.applications.show', $gstApp->id))
        ->assertSuccessful()
        ->assertSee('BHAGWATI TRADERS')
        ->assertSee('Retail, Active')
        ->assertSee('12-Month GST Filing Compliance Tracker')
        ->assertDontSee('ErrorException')
        ->assertDontSee('Array to string conversion');
});

it('allows updating status of a gst annual package application without errors', function () {
    $service = Service::firstOrCreate(
        ['slug' => 'gst-annual-package'],
        ['name' => 'GST Annual Package', 'price' => 3000, 'active' => true]
    );

    $gstApp = Application::factory()->create([
        'service_id' => $service->id,
        'status' => ApplicationStatus::IN_PROGRESS,
        'form_data' => [
            'pan_number' => 'BITPK8269B',
            'firm_name' => 'BHAGWATI TRADERS',
            'gst_monthly_filings' => [
                ['month_key' => '2026-09', 'month_label' => 'September 2026', 'status' => 'PENDING', 'filed_at' => null, 'arn' => null],
            ],
        ],
    ]);

    // Admin updates status to COMPLETED
    actingAs($this->admin)
        ->from(route('admin.applications.show', $gstApp->id))
        ->patch(route('admin.applications.updateStatus', $gstApp->id), [
            'status' => 'COMPLETED',
        ])
        ->assertRedirect(route('admin.applications.show', $gstApp->id))
        ->assertSessionHas('success');

    expect($gstApp->fresh()->status)->toBe(ApplicationStatus::COMPLETED);

    // Follow redirect to show page to ensure no crash on render
    actingAs($this->admin)
        ->get(route('admin.applications.show', $gstApp->id))
        ->assertSuccessful()
        ->assertSee('COMPLETED')
        ->assertDontSee('Array to string conversion');
});

it('allows admin to update gst monthly filing status, arn, and notes with special characters', function () {
    $service = Service::firstOrCreate(
        ['slug' => 'gst-annual-package'],
        ['name' => 'GST Annual Package', 'price' => 3000, 'active' => true]
    );

    $gstApp = Application::factory()->create([
        'service_id' => $service->id,
        'status' => ApplicationStatus::IN_PROGRESS,
        'form_data' => [
            'pan_number' => 'BITPK8269B',
            'firm_name' => 'BHAGWATI TRADERS',
            'gst_monthly_filings' => [
                ['month_key' => '2026-09', 'month_label' => 'September 2026', 'status' => 'PENDING', 'filed_at' => null, 'arn' => null, 'notes' => null],
            ],
        ],
    ]);

    actingAs($this->admin)
        ->from(route('admin.applications.show', $gstApp->id))
        ->post(route('admin.applications.gst-monthly-filing.update', $gstApp->id), [
            'month_key' => '2026-09',
            'status' => 'FILED',
            'filed_at' => '2026-10-16',
            'arn' => 'AA070326012345A',
            'notes' => "Client's return filed on time with 3B challan.",
        ])
        ->assertRedirect(route('admin.applications.show', $gstApp->id))
        ->assertSessionHas('success');

    $freshFilings = $gstApp->fresh()->gst_monthly_filings;
    $sep = collect($freshFilings)->firstWhere('month_key', '2026-09');
    expect($sep['status'])->toBe('FILED')
        ->and($sep['arn'])->toBe('AA070326012345A')
        ->and($sep['notes'])->toContain("Client's return");

    // Show page should render with the updated month details
    actingAs($this->admin)
        ->get(route('admin.applications.show', $gstApp->id))
        ->assertSuccessful()
        ->assertSee('AA070326012345A')
        ->assertDontSee('Array to string conversion');
});

it('allows clearing filed_at and arn when resetting monthly filing to PENDING', function () {
    $service = Service::firstOrCreate(
        ['slug' => 'gst-annual-package'],
        ['name' => 'GST Annual Package', 'price' => 3000, 'active' => true]
    );

    $gstApp = Application::factory()->create([
        'service_id' => $service->id,
        'status' => ApplicationStatus::IN_PROGRESS,
        'form_data' => [
            'pan_number' => 'BITPK8269B',
            'firm_name' => 'BHAGWATI TRADERS',
            'gst_monthly_filings' => [
                ['month_key' => '2026-09', 'month_label' => 'September 2026', 'status' => 'FILED', 'filed_at' => '2026-10-16', 'arn' => 'OLD_ARN_123', 'notes' => 'Old note'],
            ],
        ],
    ]);

    actingAs($this->admin)
        ->from(route('admin.applications.show', $gstApp->id))
        ->post(route('admin.applications.gst-monthly-filing.update', $gstApp->id), [
            'month_key' => '2026-09',
            'status' => 'PENDING',
            'filed_at' => null,
            'arn' => null,
            'notes' => null,
        ])
        ->assertRedirect(route('admin.applications.show', $gstApp->id))
        ->assertSessionHas('success');

    $freshFilings = $gstApp->fresh()->gst_monthly_filings;
    $sep = collect($freshFilings)->firstWhere('month_key', '2026-09');
    expect($sep['status'])->toBe('PENDING')
        ->and($sep['filed_at'])->toBeNull()
        ->and($sep['arn'])->toBeNull();
});

it('allows team operator to update status and save notes on assigned applications', function () {
    $teamUser = User::factory()->create(['role' => 'TEAM']);
    $application = Application::factory()->create([
        'assigned_to' => $teamUser->id,
        'status' => ApplicationStatus::SUBMITTED,
    ]);

    // Team user saves note while status is SUBMITTED
    actingAs($teamUser)
        ->post(route('team.applications.status', $application->id), [
            'status' => 'SUBMITTED',
            'pending_reason' => 'Waiting for Aadhaar verification',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($application->fresh()->pending_reason)->toBe('Waiting for Aadhaar verification');

    // Team user changes status to IN_PROGRESS
    actingAs($teamUser)
        ->post(route('team.applications.status', $application->id), [
            'status' => 'IN_PROGRESS',
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($application->fresh()->status)->toBe(ApplicationStatus::IN_PROGRESS);
});

it('keeps the original completion period when a completed application is saved again', function (string $role, string $method, string $routeName) {
    $actor = $role === 'ADMIN' ? $this->admin : User::factory()->create(['role' => $role]);
    $originalCompletion = now()->subMonthNoOverflow()->startOfMonth();
    $this->application->update([
        'assigned_to' => $actor->id,
        'status' => ApplicationStatus::COMPLETED,
        'completed_at' => $originalCompletion,
    ]);

    $url = route($routeName, $this->application->id);

    actingAs($actor)->call($method, $url, ['status' => 'COMPLETED'])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($this->application->fresh()->completed_at->equalTo($originalCompletion))->toBeTrue();

    $this->application->update(['status' => ApplicationStatus::IN_PROGRESS]);

    $this->freezeSecond();
    actingAs($actor)->call($method, $url, ['status' => 'COMPLETED'])
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($this->application->fresh()->completed_at->equalTo(now()))->toBeTrue();
})->with([
    'admin' => ['ADMIN', 'PATCH', 'admin.applications.updateStatus'],
    'operator' => ['TEAM', 'POST', 'team.applications.status'],
]);
