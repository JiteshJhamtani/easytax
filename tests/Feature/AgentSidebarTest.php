<?php

use App\Models\User;

it('shows the application shortcut and preserves agent sidebar permissions', function (bool $child, bool $recruit): void {
    $agent = User::factory()->create([
        'role' => 'AGENT',
        'parent_id' => $child ? User::factory()->create(['role' => 'AGENT'])->id : null,
        'can_recruit' => $recruit,
        'is_active' => true,
    ]);

    $view = $this->actingAs($agent)->withoutVite()->view('layouts.agent');
    $view->assertSeeInOrder(['Dashboard', 'href="'.url('services').'" wire:navigate class="sb-item sb-new-application"', 'New Application', '>Applications<', 'ITR Filing', 'GST Registration', 'GST Return', 'Other Apps'], false)
        ->assertDontSee('More Services');

    foreach (['Team & Earnings', 'My Team', 'Team Pricing', 'Margin Earnings'] as $label) {
        if ($recruit) {
            $view->assertSee($label, false);
        } else {
            $view->assertDontSee($label, false);
        }
    }

    if ($child) {
        $view->assertDontSee('Gifts & Rewards', false);
    } else {
        $view->assertSee('Gifts & Rewards', false);
    }
})->with([[false, true], [false, false], [true, true], [true, false]]);

it('highlights only the current sidebar destination', function (string $role, bool $child, string $page, array $query, string $label): void {
    $user = User::factory()->create([
        'role' => strtoupper($role),
        'is_active' => true,
        'parent_id' => $child ? User::factory()->create(['role' => 'AGENT'])->id : null,
    ]);

    $response = $this->actingAs($user)->withoutVite()->get(route($role.'.'.$page, $query))->assertOk();
    preg_match_all('/class="sb-item active" data-label="([^"]+)"/', $response->getContent(), $matches);
    expect($matches[1])->toBe([$label]);
})->with([
    ['agent', false, 'dashboard', [], 'Dashboard'],
    ['agent', true, 'dashboard', [], 'Dashboard'],
    ['agent', false, 'applications.index', [], 'Other Apps'],
    ['agent', true, 'applications.index', ['type' => 'gst-registration'], 'GST Registration'],
    ['admin', false, 'dashboard', [], 'Dashboard'],
    ['admin', false, 'applications.index', ['tab' => 'website'], 'Website Orders'],
    ['admin', false, 'applications.index', ['tab' => 'website', 'type' => 'other'], 'Website Orders'],
    ['admin', false, 'applications.index', [], 'Other Apps'],
]);
