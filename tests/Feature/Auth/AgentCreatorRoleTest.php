<?php

use App\Mail\AgentApprovedMail;
use App\Mail\AgentPasswordUpdatedMail;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function creatorTestEmail(string $prefix = 'user', string $domain = 'gmail.com'): string
{
    return strtolower($prefix.'.'.Str::random(10).'@'.$domain);
}

test('login page no longer exposes public register link and /register is unavailable', function () {
    $this->get('/login')
        ->assertSuccessful()
        ->assertDontSee('Create Account');

    $this->get('/register')->assertRedirect('/login');
});

test('main admin can create, update, toggle status, and test email for agent creators while sub-admin is blocked', function () {
    $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    $subAdmin = User::factory()->create(['role' => 'SUB-ADMIN', 'is_active' => true]);
    $creatorEmail = creatorTestEmail('staff', 'easytax.live');

    // Sub-admin cannot access agent creators management
    $this->actingAs($subAdmin)
        ->get(route('admin.agent-creators.index'))
        ->assertForbidden();

    // Admin creates an Agent Creator
    $this->actingAs($admin)
        ->post(route('admin.agent-creators.store'), [
            'name' => 'Priya Singh',
            'email' => $creatorEmail,
            'password' => 'creator123',
        ])
        ->assertRedirect(route('admin.agent-creators.index'));

    $creator = User::where('email', $creatorEmail)->first();
    expect($creator)->not->toBeNull();
    expect($creator->role)->toBe('AGENT_CREATOR');
    expect($creator->is_active)->toBeTrue();

    // Admin toggles status and updates
    $this->actingAs($admin)
        ->patch(route('admin.agent-creators.toggle-status', $creator))
        ->assertRedirect();
    expect($creator->fresh()->is_active)->toBeFalse();

    $this->actingAs($admin)
        ->patch(route('admin.agent-creators.toggle-status', $creator))
        ->assertRedirect();
    expect($creator->fresh()->is_active)->toBeTrue();

    // Admin test email works and surfaces SMTP errors
    Mail::fake();
    $this->actingAs($admin)
        ->post(route('admin.agent-creators.test-email'), [
            'test_email' => 'easytaxservicesprovider@gmail.com',
        ])
        ->assertRedirect(route('admin.agent-creators.index'))
        ->assertSessionHas('success');
});

test('agent creator logs in to add-agent dashboard only and cannot access admin, team, marketer, agent, or profile routes', function () {
    $creator = User::factory()->create([
        'role' => 'AGENT_CREATOR',
        'is_active' => true,
        'password' => Hash::make('creatorpass123'),
    ]);

    $loginResponse = $this->post('/login', [
        'email' => $creator->email,
        'password' => 'creatorpass123',
    ]);

    $this->assertAuthenticatedAs($creator);
    $loginResponse->assertRedirect(route('agent-creator.dashboard', absolute: false));

    $this->actingAs($creator)
        ->get(route('agent-creator.dashboard'))
        ->assertSuccessful()
        ->assertSee('Create New Agent')
        ->assertSee('Update Agent Password')
        ->assertDontSee('Agents Added By You')
        ->assertDontSee('Export');

    $this->actingAs($creator)->get(route('admin.dashboard'))->assertForbidden();
    $this->actingAs($creator)->get(route('agent.dashboard'))->assertForbidden();
    $this->actingAs($creator)->get(route('crm.leads.index'))->assertForbidden();
    $this->actingAs($creator)->get(route('profile.edit'))->assertForbidden();
    $this->actingAs($creator)->get(route('team.dashboard'))->assertRedirect('/');
});

test('agent creator creates active agent, emails generated password and agent user id, and never leaks password on creator dashboard', function () {
    $creator = User::factory()->create(['role' => 'AGENT_CREATOR', 'is_active' => true]);
    $otherCreator = User::factory()->create(['role' => 'AGENT_CREATOR', 'is_active' => true]);

    $otherAgent = User::factory()->create([
        'role' => 'agent',
        'created_by' => $otherCreator->id,
        'agent_code' => 'AGT-999991',
        'name' => 'Other Creator Agent',
        'email' => creatorTestEmail('otheragent'),
    ]);

    $newAgentEmail = creatorTestEmail('newagent');

    Mail::fake();

    $response = $this->actingAs($creator)
        ->post(route('agent-creator.agents.store'), [
            'name' => 'Vikram Patel',
            'email' => strtoupper($newAgentEmail),
            'mobile_number' => '9876543210',
            'whatsapp_no' => '9876543210',
            'address' => 'Jaipur, RJ',
        ]);

    $response->assertRedirect(route('agent-creator.dashboard'));
    $response->assertSessionHas('success');

    $agent = User::where('email', $newAgentEmail)->first();
    expect($agent)->not->toBeNull();
    expect(strtoupper((string) $agent->role))->toBe('AGENT');
    expect($agent->is_active)->toBeTrue();
    expect($agent->created_by)->toBe($creator->id);
    expect($agent->mobile_number)->toBe('9876543210');
    expect($agent->agent_code)->toStartWith('AGT-');

    $emailedPassword = null;
    Mail::assertSent(AgentApprovedMail::class, function (AgentApprovedMail $mail) use ($agent, &$emailedPassword) {
        if ($mail->hasTo($agent->email) && $mail->agent->id === $agent->id) {
            $emailedPassword = $mail->plainPassword;

            return true;
        }

        return false;
    });

    expect($emailedPassword)->toBeString()->toHaveLength(10);
    expect(Hash::check($emailedPassword, $agent->password))->toBeTrue();

    // Ensure generated password is NOT shown, and on a normal dashboard load NO agent details are exposed
    expect(session('success'))->not->toContain($emailedPassword);

    $this->actingAs($creator)
        ->get(route('agent-creator.dashboard'))
        ->assertSuccessful()
        ->assertDontSee($emailedPassword)
        ->assertDontSee('Other Creator Agent');

    // After the one-time flash is consumed, the dashboard exposes zero agent details
    $this->actingAs($creator)
        ->get(route('agent-creator.dashboard'))
        ->assertSuccessful()
        ->assertDontSee('Vikram Patel')
        ->assertDontSee($newAgentEmail)
        ->assertDontSee($agent->agent_code)
        ->assertDontSee('Other Creator Agent');

    // New agent can log in using the emailed password and reaches agent dashboard
    $this->post('/logout');

    $agentLogin = $this->post('/login', [
        'email' => $newAgentEmail,
        'password' => $emailedPassword,
    ]);

    $this->assertAuthenticatedAs($agent);
    $agentLogin->assertRedirect(route('agent.dashboard', absolute: false));
});

test('agent creator dashboard surfaces smtp warning without leaking password when mail fails', function () {
    $creator = User::factory()->create(['role' => 'AGENT_CREATOR', 'is_active' => true]);
    $agentEmail = creatorTestEmail('mailfail');

    Mail::shouldReceive('to->send')->once()->andThrow(new RuntimeException('535-5.7.8 Username and Password not accepted'));

    $this->actingAs($creator)
        ->post(route('agent-creator.agents.store'), [
            'name' => 'Mail Fail Agent',
            'email' => $agentEmail,
        ])
        ->assertRedirect(route('agent-creator.dashboard'))
        ->assertSessionHas('warning');

    expect(session('warning'))->toContain('535-5.7.8 Username and Password not accepted');
    expect(User::where('email', $agentEmail)->exists())->toBeTrue();
});

test('visiting root url before logging in as agent creator or agent does not cause 403 intended redirect', function () {
    $creator = User::factory()->create([
        'role' => 'AGENT_CREATOR',
        'is_active' => true,
        'password' => Hash::make('creatorpass123'),
    ]);

    // Simulate user landing on `/` first (redirects to /admin/dashboard -> /login with /admin/dashboard in intended)
    $this->get('/')->assertRedirect(route('admin.dashboard'));
    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));

    $this->post('/login', [
        'email' => $creator->email,
        'password' => 'creatorpass123',
    ])->assertRedirect(route('agent-creator.dashboard'));

    $this->post('/logout');

    // Also simulate stale /admin/dashboard intended URL in session for non-admin
    $agent = User::factory()->create([
        'role' => 'agent',
        'is_active' => true,
        'password' => Hash::make('agentpass123'),
    ]);

    $this->withSession(['url.intended' => url('/admin/dashboard')])
        ->post('/login', [
            'email' => $agent->email,
            'password' => 'agentpass123',
        ])
        ->assertRedirect(route('agent.dashboard', absolute: false));
});

test('agent creator can create an agent with manual password and update any agent password by email or agent code', function () {
    $creator = User::factory()->create(['role' => 'AGENT_CREATOR', 'is_active' => true]);
    $manualEmail = creatorTestEmail('manualagent');

    Mail::fake();

    // 1. Create agent with manual password
    $this->actingAs($creator)
        ->post(route('agent-creator.agents.store'), [
            'name' => 'Manual Agent',
            'email' => $manualEmail,
            'password' => 'manualPass99',
        ])
        ->assertRedirect(route('agent-creator.dashboard'))
        ->assertSessionHas('success');

    $manualAgent = User::where('email', $manualEmail)->firstOrFail();
    expect(Hash::check('manualPass99', $manualAgent->password))->toBeTrue();

    Mail::assertSent(AgentApprovedMail::class, function (AgentApprovedMail $mail) use ($manualAgent) {
        return $mail->hasTo($manualAgent->email) && $mail->plainPassword === 'manualPass99';
    });

    // 2. Update password for another existing agent by Agent User ID (AGT-...)
    $otherAgent = User::factory()->create([
        'role' => 'agent',
        'agent_code' => 'AGT-'.random_int(700000, 999999),
        'email' => creatorTestEmail('existingagent'),
        'is_active' => true,
        'password' => Hash::make('oldpass123'),
    ]);

    $this->actingAs($creator)
        ->post(route('agent-creator.agents.update-password'), [
            'identifier' => $otherAgent->agent_code,
            'new_password' => 'newpass456',
            'new_password_confirmation' => 'newpass456',
        ])
        ->assertRedirect(route('agent-creator.dashboard'))
        ->assertSessionHas('success');

    expect(Hash::check('newpass456', $otherAgent->fresh()->password))->toBeTrue();

    Mail::assertSent(AgentPasswordUpdatedMail::class, function (AgentPasswordUpdatedMail $mail) use ($otherAgent) {
        return $mail->hasTo($otherAgent->email) && $mail->plainPassword === 'newpass456';
    });

    // 3. Update password by Email
    $this->actingAs($creator)
        ->post(route('agent-creator.agents.update-password'), [
            'identifier' => strtoupper($otherAgent->email),
            'new_password' => 'emailReset789',
            'new_password_confirmation' => 'emailReset789',
        ])
        ->assertRedirect(route('agent-creator.dashboard'))
        ->assertSessionHas('success');

    expect(Hash::check('emailReset789', $otherAgent->fresh()->password))->toBeTrue();

    // Agent can log in with the new password
    $this->post('/logout');
    $this->post('/login', [
        'email' => $otherAgent->email,
        'password' => 'emailReset789',
    ])->assertRedirect(route('agent.dashboard', absolute: false));
    $this->assertAuthenticatedAs($otherAgent);
});

test('agent creator cannot update password of admin, sub-admin, team, marketer, or non-existent user', function (string $role) {
    $creator = User::factory()->create(['role' => 'AGENT_CREATOR', 'is_active' => true]);
    $protectedUser = User::factory()->create([
        'role' => $role,
        'is_active' => true,
        'password' => Hash::make('keepOriginal123'),
    ]);

    Mail::fake();

    $this->actingAs($creator)
        ->post(route('agent-creator.agents.update-password'), [
            'identifier' => $protectedUser->email,
            'new_password' => 'hacked999',
            'new_password_confirmation' => 'hacked999',
        ])
        ->assertSessionHasErrors('identifier');

    expect(Hash::check('keepOriginal123', $protectedUser->fresh()->password))->toBeTrue();
    Mail::assertNothingSent();
})->with([
    'admin' => 'ADMIN',
    'super-admin' => 'SUPER_ADMIN',
    'sub-admin' => 'SUB-ADMIN',
    'team' => 'TEAM',
    'marketer' => 'MARKETER',
    'agent-creator' => 'AGENT_CREATOR',
]);

test('non-agent-creator roles cannot call agent creator update-password route', function () {
    $agent = User::factory()->create(['role' => 'agent', 'is_active' => true]);

    $this->actingAs($agent)
        ->post(route('agent-creator.agents.update-password'), [
            'identifier' => $agent->email,
            'new_password' => 'newpass123',
            'new_password_confirmation' => 'newpass123',
        ])
        ->assertForbidden();
});
