<?php

use App\Mail\AgentApprovedMail;
use App\Mail\AgentRejectedMail;
use App\Models\AgentRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\AgentRegistrationService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function uniqueTestEmail(string $prefix = 'user', string $domain = 'gmail.com'): string
{
    return strtolower($prefix.'.'.Str::random(10).'@'.$domain);
}

test('admin recipients include configured setting, mail from address, and active main admins', function () {
    config(['mail.from.address' => 'easytaxservicesprovider@gmail.com']);

    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'email' => uniqueTestEmail('mainadmin', 'easytax.live'),
        'is_active' => true,
    ]);

    $subAdmin = User::factory()->create([
        'role' => 'SUB-ADMIN',
        'email' => uniqueTestEmail('subadmin', 'easytax.live'),
        'is_active' => true,
    ]);

    $extraEmail = uniqueTestEmail('extra.admin');
    Setting::set('agent_approval_admin_email', $extraEmail);

    $recipients = (new AgentRegistrationService)->resolveAdminRecipients();

    expect($recipients)->toContain('easytaxservicesprovider@gmail.com');
    expect($recipients)->toContain($admin->email);
    expect($recipients)->toContain($extraEmail);
    expect($recipients)->not->toContain($subAdmin->email);
});

test('pending and rejected legacy requests get clear message when trying to log in', function () {
    $waitingEmail = uniqueTestEmail('waiting');
    $declinedEmail = uniqueTestEmail('declined');

    AgentRequest::create([
        'name' => 'Pending Agent',
        'email' => $waitingEmail,
        'status' => AgentRequest::STATUS_PENDING,
    ]);

    $this->post('/login', [
        'email' => $waitingEmail,
        'password' => 'anything123',
    ])->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toContain('pending admin approval');

    AgentRequest::create([
        'name' => 'Declined Agent',
        'email' => $declinedEmail,
        'status' => AgentRequest::STATUS_REJECTED,
    ]);

    $this->post('/login', [
        'email' => $declinedEmail,
        'password' => 'anything123',
    ])->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toContain('declined');
    $this->assertGuest();
});

test('sub-admin and non-admin roles cannot access, approve, reject, or test email on agent requests', function (string $role) {
    $actor = User::factory()->create(['role' => $role, 'is_active' => true]);
    $agentRequest = AgentRequest::create([
        'name' => 'Test Applicant',
        'email' => uniqueTestEmail('applicant'),
        'status' => AgentRequest::STATUS_PENDING,
    ]);

    $this->actingAs($actor)
        ->get(route('admin.agent-requests.index'))
        ->assertForbidden();

    $this->actingAs($actor)
        ->post(route('admin.agent-requests.approve', $agentRequest))
        ->assertForbidden();

    $this->actingAs($actor)
        ->post(route('admin.agent-requests.reject', $agentRequest))
        ->assertForbidden();

    $this->actingAs($actor)
        ->post(route('admin.agent-requests.test-email'), ['test_email' => 'someone@gmail.com'])
        ->assertForbidden();
})->with([
    'sub-admin' => 'SUB-ADMIN',
    'agent' => 'AGENT',
    'team' => 'TEAM',
    'marketer' => 'MARKETER',
    'agent-creator' => 'AGENT_CREATOR',
]);

test('admin approval of pending request generates password, emails it to agent, and agent can log in', function () {
    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'email' => uniqueTestEmail('bossadmin'),
        'is_active' => true,
    ]);

    $applicantEmail = uniqueTestEmail('anita.verma');

    Mail::fake();

    $agentRequest = (new AgentRegistrationService)->submitRequest([
        'name' => 'Anita Verma',
        'email' => $applicantEmail,
        'mobile_number' => '9812345678',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.agent-requests.approve', $agentRequest))
        ->assertRedirect(route('admin.agent-requests.index'))
        ->assertSessionHas('success');

    $agent = User::where('email', $applicantEmail)->firstOrFail();
    expect(strtoupper((string) $agent->role))->toBe('AGENT');
    expect($agent->is_active)->toBeTrue();
    expect($agent->mobile_number)->toBe('9812345678');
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

    $this->post('/logout');

    $this->post('/login', [
        'email' => $applicantEmail,
        'password' => $emailedPassword,
    ])->assertRedirect(route('agent.dashboard', absolute: false));

    $this->assertAuthenticatedAs($agent);
});

test('admin can reject pending request and applicant receives rejection email without user creation', function () {
    $admin = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
    $rejectEmail = uniqueTestEmail('rejectme');

    $agentRequest = AgentRequest::create([
        'name' => 'Rejected User',
        'email' => $rejectEmail,
        'status' => AgentRequest::STATUS_PENDING,
    ]);

    Mail::fake();

    $this->actingAs($admin)
        ->post(route('admin.agent-requests.reject', $agentRequest), [
            'rejection_reason' => 'Incomplete business details',
        ])
        ->assertRedirect(route('admin.agent-requests.index'))
        ->assertSessionHas('success');

    $agentRequest->refresh();
    expect($agentRequest->status)->toBe(AgentRequest::STATUS_REJECTED);
    expect(User::where('email', $rejectEmail)->exists())->toBeFalse();

    Mail::assertSent(AgentRejectedMail::class, function (AgentRejectedMail $mail) use ($rejectEmail) {
        return $mail->hasTo($rejectEmail);
    });
});
