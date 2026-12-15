<?php

use App\Models\Application;
use App\Models\Service;
use App\Models\User;

it('paginates assigned tasks and retains full session totals when searching and sorting', function () {
    $operator = User::factory()->create(['role' => 'TEAM']);
    $otherOperator = User::factory()->create(['role' => 'TEAM']);
    $service = Service::factory()->create(['name' => 'Standard filing']);
    $review = Service::factory()->create(['name' => 'Annual review']);
    $session = '2025-26 S1';
    $tasks = Application::factory()->state([
        'assigned_to' => $operator->id,
        'session_label' => $session,
        'service_id' => $service->id,
        'status' => 'SUBMITTED',
    ]);
    $oldest = $tasks->create();
    $tasks->count(9)->create();
    $completed = $tasks->create(['status' => 'COMPLETED', 'service_id' => $review->id]);
    Application::whereKey($completed->id)->update(['session_label' => null, 'created_at' => '2025-10-01']);
    $tasks->create(['assigned_to' => $otherOperator->id]);
    $tasks->create(['session_label' => '2025-26 S2']);

    $this->actingAs($operator);
    $first = $this->get(route('team.dashboard', ['session' => $session]))
        ->assertSuccessful()
        ->assertSeeText('Showing 1 to 10 of 11 entries')
        ->assertDontSee(route('team.applications.show', $oldest));
    expect($first->viewData('applications')->count())->toBe(10)
        ->and($first->viewData('applications')->first()->id)->toBe($completed->id);
    $this->get(route('team.dashboard', ['session' => $session, 'page' => 2]))
        ->assertSuccessful()
        ->assertSee(route('team.applications.show', $oldest));

    $filtered = $this->get(route('team.dashboard', [
        'session' => $session,
        'search' => 'review completed',
        'sort' => 'service',
        'direction' => 'asc',
        'per_page' => 25,
    ]))->assertSuccessful()->assertSeeText('Showing 1 to 1 of 1 entries');
    $totals = $filtered->viewData('totals');
    expect((int) $totals->assigned)->toBe(11)
        ->and((int) $totals->active)->toBe(10)
        ->and((int) $totals->completed)->toBe(1)
        ->and($filtered->viewData('applications')->first()->id)->toBe($completed->id)
        ->and($filtered->viewData('applications')->perPage())->toBe(25);

    $ascending = $this->get(route('team.dashboard', ['session' => $session, 'sort' => 'id', 'direction' => 'asc']))
        ->assertSuccessful();
    expect($ascending->viewData('applications')->first()->id)->toBe($oldest->id);
});
