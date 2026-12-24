<?php

use App\Enums\ApplicationStatus;
use App\Enums\PaymentStatus;
use App\Models\Application;
use App\Models\Gift;
use App\Models\Service;
use App\Models\User;
use App\Services\AgentDashboardService;
use App\Services\SessionResolver;
use Livewire\Livewire;

beforeEach(function () {
    Gift::query()->delete();
    $this->service = Service::firstOrCreate(
        ['slug' => 'itr-filing'],
        ['name' => 'ITR Filing', 'active' => true, 'price' => 100, 'commission_type' => 'flat', 'commission_value' => 10]
    );

    $this->service2 = Service::firstOrCreate(
        ['slug' => 'gst-reg-audit'],
        ['name' => 'GST Registration Audit', 'active' => true, 'price' => 500, 'commission_type' => 'flat', 'commission_value' => 50]
    );

    $this->agent = User::factory()->create([
        'name' => 'Audit Agent One',
        'agent_code' => 'AGT-'.fake()->numerify('######'),
        'role' => 'AGENT',
        'is_active' => true,
        'parent_id' => null,
    ]);

    $this->admin = User::factory()->create([
        'role' => 'ADMIN',
        'is_active' => true,
    ]);
});

it('inspects and verifies that 15 completed ITRs correctly marks 15-target silver coin as completed and shows progress for 25 target', function () {
    // 1. Create 3 tiered monthly gifts for ITR Filing
    $gift5 = Gift::create(['name' => 'Rs 200 Wallet', 'period_type' => 'monthly', 'is_active' => true]);
    $g5 = $gift5->conditionGroups()->create(['sort_order' => 0]);
    $g5->conditions()->create(['service_id' => $this->service->id, 'min_count' => 5]);

    $gift15 = Gift::create(['name' => '2 Gms Silver Coin', 'period_type' => 'monthly', 'is_active' => true]);
    $g15 = $gift15->conditionGroups()->create(['sort_order' => 0]);
    $g15->conditions()->create(['service_id' => $this->service->id, 'min_count' => 15]);

    $gift25 = Gift::create(['name' => 'Xiaomi Powerbank', 'period_type' => 'monthly', 'is_active' => true]);
    $g25 = $gift25->conditionGroups()->create(['sort_order' => 0]);
    $g25->conditions()->create(['service_id' => $this->service->id, 'min_count' => 25]);

    // 2. Create 15 completed applications for this agent this month
    for ($i = 0; $i < 15; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now(),
            'amount' => 100,
        ]);
    }

    $service = app(AgentDashboardService::class);
    $groups = $service->getMilestoneGroups($this->agent->id);

    expect($groups)->toHaveCount(1);
    $group = $groups[0];

    expect($group['agent_count'])->toBe(15);
    expect($group['milestones'])->toHaveCount(3);

    // Milestone 0: Rs 200 Wallet (5) -> unlocked: true
    expect($group['milestones'][0]['name'])->toBe('Rs 200 Wallet');
    expect($group['milestones'][0]['min_count'])->toBe(5);
    expect($group['milestones'][0]['unlocked'])->toBeTrue();

    // Milestone 1: 2 Gms Silver Coin (15) -> unlocked: true
    expect($group['milestones'][1]['name'])->toBe('2 Gms Silver Coin');
    expect($group['milestones'][1]['min_count'])->toBe(15);
    expect($group['milestones'][1]['unlocked'])->toBeTrue();

    // Milestone 2: Xiaomi Powerbank (25) -> unlocked: false, needed: 10
    expect($group['milestones'][2]['name'])->toBe('Xiaomi Powerbank');
    expect($group['milestones'][2]['min_count'])->toBe(25);
    expect($group['milestones'][2]['unlocked'])->toBeFalse();
    expect($group['milestones'][2]['needed'])->toBe(10);

    // Now test the agent view response: every milestone card must be rendered in HTML
    $response = $this->actingAs($this->agent)->get(route('agent.gifts'));
    $response->assertSuccessful();
    $response->assertSee('Rs 200 Wallet');
    $response->assertSee('2 Gms Silver Coin');
    $response->assertSee('Xiaomi Powerbank');
    $response->assertSee('Target');
    $response->assertSee('Eligible');
    $response->assertSee('Pending');
});

it('ignores non-completed applications or applications completed outside the period window', function () {
    $gift = Gift::create(['name' => 'Monthly Gift 10', 'period_type' => 'monthly', 'is_active' => true]);
    $g = $gift->conditionGroups()->create(['sort_order' => 0]);
    $g->conditions()->create(['service_id' => $this->service->id, 'min_count' => 10]);

    // 5 COMPLETED this month
    for ($i = 0; $i < 5; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now(),
            'amount' => 100,
        ]);
    }

    // 5 SUBMITTED / PENDING this month (should NOT count toward gift)
    for ($i = 0; $i < 5; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::SUBMITTED,
            'payment_status' => PaymentStatus::PAID,
            'created_at' => now(),
            'amount' => 100,
        ]);
    }

    // 5 COMPLETED last month (should NOT count for monthly gift)
    for ($i = 0; $i < 5; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now()->subMonths(2),
            'amount' => 100,
        ]);
    }

    $service = app(AgentDashboardService::class);
    $groups = $service->getMilestoneGroups($this->agent->id);

    expect($groups[0]['agent_count'])->toBe(5);
    expect($groups[0]['milestones'][0]['unlocked'])->toBeFalse();
    expect($groups[0]['milestones'][0]['needed'])->toBe(5);
});

it('handles composite multi-service conditions requiring multiple services to qualify', function () {
    $bundleGift = Gift::create(['name' => 'Mega Combo Kit', 'period_type' => 'monthly', 'is_active' => true]);
    $group = $bundleGift->conditionGroups()->create(['sort_order' => 0]);
    $group->conditions()->create(['service_id' => $this->service->id, 'min_count' => 5]);
    $group->conditions()->create(['service_id' => $this->service2->id, 'min_count' => 3]);

    // Agent has 5 ITR filings and only 2 GST Registrations -> Not unlocked yet
    for ($i = 0; $i < 5; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now(),
            'amount' => 100,
        ]);
    }
    for ($i = 0; $i < 2; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service2->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now(),
            'amount' => 500,
        ]);
    }

    $service = app(AgentDashboardService::class);
    $groups = $service->getMilestoneGroups($this->agent->id);
    expect($groups[0]['milestones'][0]['unlocked'])->toBeFalse();

    // Complete 1 more GST registration
    Application::create([
        'agent_id' => $this->agent->id,
        'service_id' => $this->service2->id,
        'status' => ApplicationStatus::COMPLETED,
        'payment_status' => PaymentStatus::PAID,
        'completed_at' => now(),
        'amount' => 500,
    ]);

    $groupsAfter = $service->getMilestoneGroups($this->agent->id);
    expect($groupsAfter[0]['milestones'][0]['unlocked'])->toBeTrue();
});

it('calculates session-based gift milestones and filters accurately', function () {
    $sessionGift = Gift::create(['name' => 'Session Star Award', 'period_type' => 'session', 'is_active' => true]);
    $group = $sessionGift->conditionGroups()->create(['sort_order' => 0]);
    $group->conditions()->create(['service_id' => $this->service->id, 'min_count' => 20]);

    $currentSession = SessionResolver::current();

    // 20 applications completed within the current session
    for ($i = 0; $i < 20; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => $currentSession['from']->copy()->addDay(),
            'amount' => 100,
        ]);
    }

    $service = app(AgentDashboardService::class);
    $groups = $service->getMilestoneGroups($this->agent->id, $currentSession['label']);

    expect($groups)->toHaveCount(1);
    expect($groups[0]['agent_count'])->toBe(20);
    expect($groups[0]['milestones'][0]['unlocked'])->toBeTrue();
});

it('admin gift eligibility hub returns accurate stats and filters out sub-agents', function () {
    $gift = Gift::create(['name' => 'Admin Test Gift', 'period_type' => 'monthly', 'is_active' => true]);
    $group = $gift->conditionGroups()->create(['sort_order' => 0]);
    $group->conditions()->create(['service_id' => $this->service->id, 'min_count' => 5]);

    // Primary agent 1: 5 completions -> eligible
    for ($i = 0; $i < 5; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now(),
            'amount' => 100,
        ]);
    }

    // Primary agent 2: 2 completions -> not eligible
    $agent2 = User::factory()->create([
        'role' => 'AGENT',
        'is_active' => true,
        'parent_id' => null,
    ]);
    for ($i = 0; $i < 2; $i++) {
        Application::create([
            'agent_id' => $agent2->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now(),
            'amount' => 100,
        ]);
    }

    // Sub-agent (parent_id is set) -> should be excluded from admin primary agent eligibility hub
    $subAgent = User::factory()->create([
        'role' => 'AGENT',
        'is_active' => true,
        'parent_id' => $this->agent->id,
    ]);
    for ($i = 0; $i < 10; $i++) {
        Application::create([
            'agent_id' => $subAgent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => now(),
            'amount' => 100,
        ]);
    }

    // Call Admin Eligibility Hub Ajax endpoint
    $response = $this->actingAs($this->admin)->getJson(route('admin.gifts.eligibility.hub', [
        'gift_id' => $gift->id,
        'year' => now()->year,
        'month' => now()->month,
    ]));

    $response->assertSuccessful();
    $data = $response->json();

    // Check eligible total is 1
    expect($data['eligible_total'])->toBe(1);

    // Check rows count: only primary agents, subAgent excluded
    $totalPrimaryAgents = User::where('role', 'AGENT')->where('is_active', true)->whereNull('parent_id')->count();
    expect($data['recordsTotal'])->toBe($totalPrimaryAgents);

    // Check server side filtering for eligible=yes
    $resYes = $this->actingAs($this->admin)->getJson(route('admin.gifts.eligibility.hub', [
        'gift_id' => $gift->id,
        'year' => now()->year,
        'month' => now()->month,
        'columns' => [
            ['data' => 'name', 'searchable' => 'true', 'search' => ['value' => '']],
            ['data' => 'agent_code', 'searchable' => 'true', 'search' => ['value' => '']],
            ['data' => 'counts.'.$this->service->id, 'searchable' => 'false', 'search' => ['value' => '']],
            ['data' => 'eligible', 'searchable' => 'true', 'search' => ['value' => 'yes']],
        ],
    ]));
    $resYes->assertSuccessful();
    $dataYes = $resYes->json();
    expect($dataYes['recordsFiltered'])->toBe(1);
    expect($dataYes['data'][0]['name'])->toBe($this->agent->name);
    expect($dataYes['data'][0]['eligible'])->toBe('yes');

    // Check server side filtering for eligible=no
    $resNo = $this->actingAs($this->admin)->getJson(route('admin.gifts.eligibility.hub', [
        'gift_id' => $gift->id,
        'year' => now()->year,
        'month' => now()->month,
        'columns' => [
            ['data' => 'name', 'searchable' => 'true', 'search' => ['value' => '']],
            ['data' => 'agent_code', 'searchable' => 'true', 'search' => ['value' => '']],
            ['data' => 'counts.'.$this->service->id, 'searchable' => 'false', 'search' => ['value' => '']],
            ['data' => 'eligible', 'searchable' => 'true', 'search' => ['value' => 'no']],
        ],
    ]));
    $resNo->assertSuccessful();
    $dataNo = $resNo->json();
    expect($dataNo['recordsFiltered'])->toBe($totalPrimaryAgents - 1);
    expect(collect($dataNo['data'])->pluck('name'))->not->toContain($this->agent->name);
});

it('service giftConditions relationship executes cleanly without SQL errors', function () {
    $gift = Gift::create(['name' => 'Service Rel Gift', 'period_type' => 'monthly', 'is_active' => true]);
    $group = $gift->conditionGroups()->create(['sort_order' => 0]);
    $cond = $group->conditions()->create(['service_id' => $this->service->id, 'min_count' => 10]);

    expect($this->service->giftConditions)->toHaveCount(1);
    expect($this->service->giftConditions->first()->id)->toBe($cond->id);
});

it('front service page resolves gift milestones across all period types including session', function () {
    $sessionGift = Gift::create(['name' => 'Session Trophy', 'period_type' => 'session', 'is_active' => true]);
    $g = $sessionGift->conditionGroups()->create(['sort_order' => 0]);
    $g->conditions()->create(['service_id' => $this->service->id, 'min_count' => 12]);

    $currentSession = SessionResolver::current();

    for ($i = 0; $i < 12; $i++) {
        Application::create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'payment_status' => PaymentStatus::PAID,
            'completed_at' => $currentSession['from']->copy()->addDay(),
            'amount' => 100,
        ]);
    }

    $response = $this->actingAs($this->agent)->get(route('services.show', $this->service->slug));
    $response->assertSuccessful();
    $response->assertSee('Session Trophy');
    $response->assertSee('Current Session');
});

it('admin gift create validation failure redirects back with old groups intact in session', function () {
    $response = $this->actingAs($this->admin)->from(route('admin.gifts.create'))->post(route('admin.gifts.store'), [
        'name' => '', // missing name triggers validation error
        'period_type' => 'monthly',
        'is_active' => 1,
        'groups' => [
            [
                'conditions' => [
                    [
                        'service_id' => $this->service->id,
                        'min_count' => 7,
                    ],
                ],
            ],
        ],
    ]);

    $response->assertRedirect(route('admin.gifts.create'));
    $response->assertSessionHasErrors(['name']);
    $response->assertSessionHas('_old_input.groups');

    $oldGroups = session('_old_input.groups');
    expect($oldGroups[0]['conditions'][0]['service_id'])->toEqual($this->service->id);
    expect($oldGroups[0]['conditions'][0]['min_count'])->toEqual(7);
});

it('refreshes visible eligibility using the selected session and preserves alternative qualification routes', function () {
    $this->travelTo(now()->setDate(2026, 12, 16)->startOfDay());

    $gift = Gift::create(['name' => 'Alternative Reward', 'period_type' => 'session', 'is_active' => true]);
    $gift->conditionGroups()->create(['sort_order' => 0]);

    $firstOption = $gift->conditionGroups()->create(['sort_order' => 1]);
    $firstOption->conditions()->create(['service_id' => $this->service->id, 'min_count' => 2]);
    $firstOption->conditions()->create(['service_id' => $this->service2->id, 'min_count' => 2]);

    $secondOption = $gift->conditionGroups()->create(['sort_order' => 2]);
    $secondOption->conditions()->create(['service_id' => $this->service2->id, 'min_count' => 1]);

    $selectedSession = '2025-26 S2';
    $application = Application::create([
        'agent_id' => $this->agent->id,
        'service_id' => $this->service2->id,
        'status' => ApplicationStatus::SUBMITTED,
        'payment_status' => PaymentStatus::PAID,
        'amount' => 100,
    ]);

    Application::create([
        'agent_id' => $this->agent->id,
        'service_id' => $this->service2->id,
        'status' => ApplicationStatus::COMPLETED,
        'payment_status' => PaymentStatus::PAID,
        'completed_at' => now(),
        'amount' => 100,
    ]);

    $this->actingAs($this->agent)
        ->get(route('agent.dashboard', ['session' => $selectedSession]))
        ->assertSuccessful()
        ->assertSee('wire:poll.30s.visible', false)
        ->assertSee('This session &bull; '.$selectedSession, false)
        ->assertSee('Alternative Reward')
        ->assertSee('1 more');

    $component = Livewire::test('agent.gift-milestones', ['sessionLabel' => $selectedSession])
        ->assertSee('Alternative Reward — 1 completed — Next reward')
        ->assertSee('1 more')
        ->assertSee('aria-current="step"', false);

    $application->update([
        'status' => ApplicationStatus::COMPLETED,
        'completed_at' => SessionResolver::fromLabel($selectedSession)['from']->copy()->addDay(),
    ]);

    $component->call('$refresh')
        ->assertSee('All milestones on this track achieved')
        ->assertSee('Alternative Reward — 1 completed — Achieved')
        ->assertDontSee('1 more');

    $this->get(route('agent.gifts', ['session' => $selectedSession]))
        ->assertSuccessful()
        ->assertSee('Alternative Reward')
        ->assertSee('Session '.$selectedSession)
        ->assertSee('Eligible');

    $application->update(['status' => ApplicationStatus::CANCELLED]);

    $component->call('$refresh')->assertSee('Alternative Reward — 1 completed — Next reward');
});

it('requires the strictest same-service target inside a qualification group', function () {
    $gift = Gift::create(['name' => 'Same-service Reward', 'period_type' => 'monthly', 'is_active' => true]);
    $group = $gift->conditionGroups()->create(['sort_order' => 0]);
    $group->conditions()->create(['service_id' => $this->service->id, 'min_count' => 1]);
    $group->conditions()->create(['service_id' => $this->service->id, 'min_count' => 3]);

    $alternative = $gift->conditionGroups()->create(['sort_order' => 1]);
    $alternative->conditions()->create(['service_id' => $this->service->id, 'min_count' => 5]);

    Gift::create(['name' => 'Missing Rules', 'period_type' => 'monthly', 'is_active' => true]);

    Application::create([
        'agent_id' => $this->agent->id,
        'service_id' => $this->service->id,
        'status' => ApplicationStatus::COMPLETED,
        'payment_status' => PaymentStatus::PAID,
        'completed_at' => now(),
        'amount' => 100,
    ]);

    $groups = app(AgentDashboardService::class)->getMilestoneGroups($this->agent->id);

    expect($groups)->toHaveCount(1)
        ->and($groups[0]['milestones'])->toHaveCount(1)
        ->and($groups[0]['milestones'][0]['min_count'])->toBe(3)
        ->and($groups[0]['milestones'][0]['needed'])->toBe(2)
        ->and($groups[0]['milestones'][0]['unlocked'])->toBeFalse();
});

it('shows the achieved, next and upcoming rewards in order with current progress', function () {
    foreach ([
        2 => 'First Progress Reward',
        5 => 'Next Progress Reward',
        9 => 'Later Progress Reward',
        12 => 'Future Progress Reward',
        15 => 'Final Progress Reward',
    ] as $target => $name) {
        $gift = Gift::create(['name' => $name, 'period_type' => 'monthly', 'is_active' => true]);
        $gift->conditionGroups()->create(['sort_order' => 0])
            ->conditions()->create(['service_id' => $this->service->id, 'min_count' => $target]);
    }

    $otherTrack = Gift::create(['name' => 'Different Service Reward', 'period_type' => 'monthly', 'is_active' => true]);
    $otherTrack->conditionGroups()->create(['sort_order' => 0])
        ->conditions()->create(['service_id' => $this->service2->id, 'min_count' => 4]);

    $bundle = Gift::create(['name' => 'Combined Services Reward', 'period_type' => 'monthly', 'is_active' => true]);
    $combinedTargets = $bundle->conditionGroups()->create(['sort_order' => 0]);
    $combinedTargets->conditions()->create(['service_id' => $this->service->id, 'min_count' => 3]);
    $combinedTargets->conditions()->create(['service_id' => $this->service2->id, 'min_count' => 2]);

    Application::factory()->count(3)->create([
        'agent_id' => $this->agent->id,
        'service_id' => $this->service->id,
        'status' => ApplicationStatus::COMPLETED,
        'payment_status' => PaymentStatus::PAID,
        'completed_at' => now(),
    ]);

    $this->actingAs($this->agent)->get(route('agent.dashboard'))
        ->assertSuccessful()
        ->assertSeeInOrder([
            'First Progress Reward — 2 completed — Achieved',
            'Next Progress Reward — 5 completed — Next reward',
            'Later Progress Reward — 9 completed — Upcoming',
            'Future Progress Reward — 12 completed — Upcoming',
            'Final Progress Reward — 15 completed — Upcoming',
            '2 more',
        ])
        ->assertSee('aria-current="step"', false)
        ->assertSee('width: 33%', false)
        ->assertSee('popovertarget="reward-preview-', false)
        ->assertSee('popover="auto" data-gift-preview', false)
        ->assertSee('Your count')
        ->assertSee('Unlocked')
        ->assertSee('2 more to unlock')
        ->assertSee('<summary', false)
        ->assertDontSee('jquery-3.6.4.min.js', false)
        ->assertDontSee('bootstrap-4.6.2.bundle.min.js', false)
        ->assertSee('Different Service Reward — 4 completed — Next reward')
        ->assertSee('Combined Services Reward — 5 completed — Next reward')
        ->assertDontSee('id="gift-milestone-track"', false);
});

it('shows every reward period and recalculates each one when the dashboard session changes', function () {
    $this->travelTo(now()->setDate(2026, 12, 17)->startOfDay());

    foreach (['monthly', 'quarterly', 'yearly', 'session'] as $period) {
        $gift = Gift::create(['name' => ucfirst($period).' Session Check', 'period_type' => $period, 'is_active' => true]);
        $gift->conditionGroups()->create(['sort_order' => 0])
            ->conditions()->create(['service_id' => $this->service->id, 'min_count' => 3]);
    }

    foreach (['2026-06-12', '2026-08-12', '2026-09-12', '2026-10-12', '2026-12-12'] as $completedAt) {
        Application::factory()->create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'completed_at' => $completedAt,
        ]);
    }

    $service = app(AgentDashboardService::class);
    $counts = fn (string $session): array => collect($service->getMilestoneGroups($this->agent->id, $session))
        ->pluck('agent_count', 'period_type')->all();

    expect($counts('2026-27 S1'))->toBe(['monthly' => 1, 'quarterly' => 2, 'yearly' => 3, 'session' => 3])
        ->and($counts('2025-26 S2'))->toBe(['monthly' => 1, 'quarterly' => 1, 'yearly' => 2, 'session' => 2]);

    $this->actingAs($this->agent)->get(route('agent.dashboard', ['session' => '2026-27 S1']))
        ->assertSuccessful()
        ->assertSee('Monthly Session Check — 3 completed — Next reward')
        ->assertSee('Quarterly Session Check — 3 completed — Next reward')
        ->assertSee('Yearly Session Check — 3 completed — Achieved')
        ->assertSee('Session Session Check — 3 completed — Achieved');

    $this->get(route('agent.dashboard', ['session' => '2025-26 S2']))
        ->assertSuccessful()
        ->assertSee('1 Jul 2026 – 31 Aug 2026')
        ->assertSee('Yearly Session Check — 3 completed — Next reward')
        ->assertSee('Session Session Check — 3 completed — Next reward');

    $quarterly = Gift::query()->where('period_type', 'quarterly')->sole();
    $this->actingAs($this->admin)->getJson(route('admin.gifts.eligibility.hub', [
        'gift_id' => $quarterly->id, 'session' => '2025-26 S2', 'year' => 2026, 'quarter' => 3,
        'search' => ['value' => $this->agent->agent_code],
    ]))
        ->assertSuccessful()
        ->assertJsonPath('data.0.counts.'.$this->service->id.'.count', 1);
});

it('keeps the dashboard rewards component restricted to active primary agents', function () {
    $subAgent = User::factory()->create([
        'role' => 'AGENT',
        'is_active' => true,
        'parent_id' => $this->agent->id,
    ]);

    $this->actingAs($subAgent)->get(route('agent.dashboard'))
        ->assertSuccessful()
        ->assertDontSee('Gift Milestones');

    Livewire::test('agent.gift-milestones', ['sessionLabel' => SessionResolver::current()['label']])
        ->assertForbidden();
});

it('groups the admin gift catalog by service and sorts by the minimum completed target', function () {
    foreach ([20 => 'Large ITR Gift', 6 => 'Small ITR Gift'] as $target => $name) {
        $gift = Gift::create(['name' => $name, 'period_type' => 'session', 'is_active' => true]);
        $gift->conditionGroups()->create(['sort_order' => 0])
            ->conditions()->create(['service_id' => $this->service->id, 'min_count' => $target]);
    }

    $gst = Gift::create(['name' => 'GST Only Gift', 'period_type' => 'monthly', 'is_active' => true]);
    $gst->conditionGroups()->create(['sort_order' => 0])
        ->conditions()->create(['service_id' => $this->service2->id, 'min_count' => 8]);

    $bundle = Gift::create(['name' => 'Combined Service Gift', 'period_type' => 'monthly', 'is_active' => true]);
    $conditions = $bundle->conditionGroups()->create(['sort_order' => 0])->conditions();
    $conditions->create(['service_id' => $this->service->id, 'min_count' => 4]);
    $conditions->create(['service_id' => $this->service->id, 'min_count' => 5]);
    $conditions->create(['service_id' => $this->service2->id, 'min_count' => 6]);

    $this->actingAs($this->admin)->get(route('admin.gifts.index'))
        ->assertSuccessful()
        ->assertSeeInOrder(['Small ITR Gift', '6 completed applications required', 'Large ITR Gift'])
        ->assertSee('Multi-service rewards')
        ->assertSee('11 completed applications required')
        ->assertSee('GST Only Gift');

    $this->get(route('admin.gifts.index', ['service_id' => $this->service2->id]))
        ->assertSuccessful()
        ->assertSee('GST Only Gift')
        ->assertSee('Combined Service Gift')
        ->assertDontSee('Small ITR Gift');
});

it('uses the selected session, status and search for the eligibility roster and complete CSV', function () {
    $gift = Gift::create(['name' => 'Historical Eligibility Export', 'period_type' => 'session', 'is_active' => true]);
    $gift->conditionGroups()->create(['sort_order' => 0])
        ->conditions()->create(['service_id' => $this->service->id, 'min_count' => 1]);

    $this->agent->update(['name' => 'Match Eligible']);
    $other = User::factory()->create(['name' => 'Match Current', 'role' => 'AGENT', 'is_active' => true, 'parent_id' => null]);
    $secondEligible = User::factory()->create(['name' => 'Match Second', 'role' => 'AGENT', 'is_active' => true, 'parent_id' => null]);
    $nonMatching = User::factory()->create(['name' => 'Unrelated Agency', 'role' => 'AGENT', 'is_active' => true, 'parent_id' => null]);

    foreach ([$this->agent, $secondEligible, $nonMatching] as $agent) {
        Application::factory()->create([
            'agent_id' => $agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'completed_at' => '2025-08-10 10:00:00',
        ]);
    }

    Application::factory()->create([
        'agent_id' => $other->id,
        'service_id' => $this->service->id,
        'status' => ApplicationStatus::COMPLETED,
        'completed_at' => now(),
    ]);

    $filters = [
        'gift_id' => $gift->id,
        'session' => '2024-25 S2',
        'filter' => 'eligible',
        'search' => ['value' => 'Match'],
        'start' => 0,
        'length' => 1,
    ];

    $this->actingAs($this->admin)->getJson(route('admin.gifts.eligibility.hub', $filters))
        ->assertSuccessful()
        ->assertJsonPath('recordsFiltered', 2)
        ->assertJsonPath('eligible_total', 2)
        ->assertJsonCount(1, 'data');

    $download = $this->get(route('admin.gifts.eligibility.export', $filters))
        ->assertSuccessful()->assertDownload('gift-eligibility-'.$gift->id.'.csv');

    $csv = $download->streamedContent();
    expect($csv)->toContain('Match Eligible', 'Match Second', 'Eligible', $this->service->name.' targets')
        ->not->toContain('Match Current', 'Unrelated Agency');

    $filters['filter'] = 'ineligible';
    $this->getJson(route('admin.gifts.eligibility.hub', $filters))
        ->assertSuccessful()
        ->assertJsonPath('recordsFiltered', 1)
        ->assertJsonPath('eligible_total', 0)
        ->assertJsonPath('data.0.name', 'Match Current');

    $this->from(route('admin.gifts.index'))->get(route('admin.gifts.eligibility', [
        'gift' => $gift->id, 'session' => '2024-25 S2', 'filter' => 'ineligible',
    ]))->assertRedirect(route('admin.gifts.eligibility.hub', [
        'gift_id' => $gift->id, 'session' => '2024-25 S2', 'filter' => 'ineligible',
    ]));

    $this->actingAs($this->agent)->get(route('admin.gifts.eligibility.export', $filters))->assertForbidden();
});

it('defaults gifts created in admin to the main financial session and shows their targets', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.gifts.store'), [
            'name' => 'Session Default Gift',
            'is_active' => true,
            'groups' => [['conditions' => [['service_id' => $this->service->id, 'min_count' => 7]]]],
        ])
        ->assertRedirect(route('admin.gifts.index'))
        ->assertSessionHas('success');

    $gift = Gift::where('name', 'Session Default Gift')->sole();
    expect($gift->period_type)->toBe('session');

    $selected = '2025-26 S2';
    $this->get(route('admin.gifts.index', ['session' => $selected]))
        ->assertSuccessful()
        ->assertSeeInOrder(['Session Default Gift', '7 completed applications required', 'Session '.$selected]);

    $this->get(route('admin.gifts.eligibility.hub', ['gift_id' => $gift->id]))
        ->assertSuccessful()
        ->assertViewHas('session', $selected);

    $this->get(route('admin.gifts.create'))
        ->assertSuccessful()
        ->assertSee('value="session" selected', false)
        ->assertSee('Financial session (S1/S2)')
        ->assertSee('Monthly')
        ->assertSee('Quarterly')
        ->assertSee('Yearly');

    $this->put(route('admin.gifts.update', $gift), [
        'name' => $gift->name,
        'is_active' => true,
        'period_type' => 'quarterly',
        'groups' => [['conditions' => [['service_id' => $this->service->id, 'min_count' => 7]]]],
    ])->assertRedirect(route('admin.gifts.index'));

    expect($gift->fresh()->period_type)->toBe('quarterly');
    $this->get(route('admin.gifts.edit', $gift))
        ->assertSuccessful()
        ->assertSee('value="quarterly" selected', false);

    $this->put(route('admin.gifts.update', $gift), [
        'name' => $gift->name,
        'is_active' => true,
        'groups' => [['conditions' => [['service_id' => $this->service->id, 'min_count' => 7]]]],
    ])->assertRedirect(route('admin.gifts.index'));

    expect($gift->fresh()->period_type)->toBe('quarterly');
});

it('uses the selected financial session for the gift milestones on the service page', function () {
    $gift = Gift::create(['name' => 'Service Session Gift', 'period_type' => 'session', 'is_active' => true]);
    $gift->conditionGroups()->create(['sort_order' => 0])
        ->conditions()->create(['service_id' => $this->service->id, 'min_count' => 2]);

    $this->travelTo(now()->setDate(2026, 12, 17)->startOfDay());
    Application::factory()->create([
        'agent_id' => $this->agent->id,
        'service_id' => $this->service->id,
        'status' => ApplicationStatus::COMPLETED,
        'completed_at' => '2026-06-10 12:00:00',
    ]);

    $this->actingAs($this->agent)->get(route('agent.dashboard', ['session' => '2025-26 S2']))
        ->assertSuccessful();

    $this->get(route('services.show', $this->service->slug))
        ->assertSuccessful()
        ->assertSee('Selected Session')
        ->assertSee('2025-26 S2')
        ->assertSee('data-count="1"', false)
        ->assertSee('Service Session Gift');
});

it('starts a session reward at the session boundary without carrying eligibility forward', function () {
    $this->travelTo(now()->setDate(2026, 9, 2)->startOfDay());
    $gift = Gift::create(['name' => 'Fresh Session Reward', 'period_type' => 'session', 'is_active' => true]);
    $gift->conditionGroups()->create(['sort_order' => 0])
        ->conditions()->create(['service_id' => $this->service->id, 'min_count' => 2]);

    foreach (['2026-08-10 12:00:00', '2026-08-31 23:59:59', '2026-09-01 00:00:00'] as $completedAt) {
        Application::factory()->create([
            'agent_id' => $this->agent->id,
            'service_id' => $this->service->id,
            'status' => ApplicationStatus::COMPLETED,
            'completed_at' => $completedAt,
        ]);
    }

    $this->actingAs($this->agent)->get(route('agent.dashboard', ['session' => '2025-26 S2']))
        ->assertSuccessful()
        ->assertSee('Fresh Session Reward — 2 completed — Achieved');

    $this->get(route('agent.dashboard', ['session' => '2026-27 S1']))
        ->assertSuccessful()
        ->assertSee('Fresh Session Reward — 2 completed — Next reward')
        ->assertSee('1 more to unlock');

    $this->actingAs($this->admin)->getJson(route('admin.gifts.eligibility.hub', [
        'gift_id' => $gift->id,
        'session' => '2026-27 S1',
        'search' => ['value' => $this->agent->agent_code],
    ]))
        ->assertSuccessful()
        ->assertJsonPath('data.0.eligible', 'no')
        ->assertJsonPath('data.0.counts.'.$this->service->id.'.count', 1);
});

it('reports the strictest repeated target within each option and the true combined target', function () {
    $gift = Gift::create(['name' => 'Strict Bundle', 'period_type' => 'session', 'is_active' => true]);
    $rules = $gift->conditionGroups()->create(['sort_order' => 0])->conditions();
    $rules->create(['service_id' => $this->service->id, 'min_count' => 2]);
    $rules->create(['service_id' => $this->service->id, 'min_count' => 4]);
    $rules->create(['service_id' => $this->service2->id, 'min_count' => 3]);

    Application::factory()->count(2)->create([
        'agent_id' => $this->agent->id,
        'service_id' => $this->service->id,
        'status' => ApplicationStatus::COMPLETED,
        'completed_at' => now(),
    ]);

    $groups = app(AgentDashboardService::class)->getMilestoneGroups($this->agent->id);
    expect($groups[0]['milestones'][0])->toMatchArray(['min_count' => 7, 'needed' => 5, 'unlocked' => false]);

    $filters = ['gift_id' => $gift->id, 'search' => ['value' => $this->agent->agent_code]];
    $this->actingAs($this->admin)->getJson(route('admin.gifts.eligibility.hub', $filters))
        ->assertSuccessful()
        ->assertJsonPath('data.0.counts.'.$this->service->id.'.targets', [4])
        ->assertJsonPath('data.0.eligible', 'no');

    $download = $this->get(route('admin.gifts.eligibility.export', $filters))->assertSuccessful();
    expect($download->streamedContent())->toContain(',2,4,0,3,"Not Eligible"')->not->toContain('2 or 4');
});
