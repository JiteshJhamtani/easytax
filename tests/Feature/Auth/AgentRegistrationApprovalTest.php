<?php

use App\Mail\AgentApprovalRequestMail;
use App\Mail\AgentApprovedMail;
use App\Mail\AgentRejectedMail;
use App\Models\AgentRequest;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function uniqueTestEmail(string $prefix = 'user', string $domain = 'gmail.com'): string
{
    return strtolower($prefix.'.'.Str::random(10).'@'.$domain);
}

test('login page links to registration and register page renders', function () {
    $this->get('/login')
        ->assertSuccessful()
        ->assertSee(route('register'));

    $this->get('/register')
        ->assertSuccessful()
        ->assertSee('Create Account');
});

test('guest registration creates pending request and emails main admins without creating user yet', function () {
    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'email' => uniqueTestEmail('mainadmin'),
        'is_active' => true,
    ]);

    $subAdmin = User::factory()->create([
        'role' => 'SUB-ADMIN',
        'email' => uniqueTestEmail('subadmin'),
        'is_active' => true,
    ]);

    $applicantEmail = uniqueTestEmail('Rahul.Sharma');

    Mail::fake();

    $response = $this->post('/register', [
        'name' => 'Rahul Sharma',
        'email' => strtoupper($applicantEmail),
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
    ]);

    $response->assertRedirect(route('login', absolute: false));
    $response->assertSessionHas('status');

    $agentRequest = AgentRequest::where('email', $applicantEmail)->first();
    expect($agentRequest)->not->toBeNull();
    expect($agentRequest->status)->toBe(AgentRequest::STATUS_PENDING);
    expect(Hash::check('secret123', $agentRequest->password))->toBeTrue();
    expect(User::where('email', $applicantEmail)->exists())->toBeFalse();

    Mail::assertSent(AgentApprovalRequestMail::class, function (AgentApprovalRequestMail $mail) use ($admin) {
        return $mail->hasTo($admin->email);
    });

    Mail::assertNotSent(AgentApprovalRequestMail::class, function (AgentApprovalRequestMail $mail) use ($subAdmin) {
        return $mail->hasTo($subAdmin->email);
    });
});

test('duplicate user email or pending request email cannot register again', function () {
    $existingEmail = uniqueTestEmail('existing');
    $pendingEmail = uniqueTestEmail('pending');

    User::factory()->create(['email' => $existingEmail]);

    Mail::fake();

    $this->post('/register', [
        'name' => 'Existing User',
        'email' => $existingEmail,
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
    ])->assertSessionHasErrors('email');

    AgentRequest::create([
        'name' => 'Pending User',
        'email' => $pendingEmail,
        'password' => Hash::make('secret123'),
        'status' => AgentRequest::STATUS_PENDING,
    ]);

    $this->post('/register', [
        'name' => 'Pending User Two',
        'email' => $pendingEmail,
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
    ])->assertSessionHasErrors('email');

    Mail::assertNothingSent();
});

test('pending and rejected applicants get clear message when trying to log in', function () {
    $waitingEmail = uniqueTestEmail('waiting');
    $declinedEmail = uniqueTestEmail('declined');

    AgentRequest::create([
        'name' => 'Pending Agent',
        'email' => $waitingEmail,
        'password' => Hash::make('secret123'),
        'status' => AgentRequest::STATUS_PENDING,
    ]);

    $this->post('/login', [
        'email' => $waitingEmail,
        'password' => 'secret123',
    ])->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toContain('pending admin approval');

    AgentRequest::create([
        'name' => 'Declined Agent',
        'email' => $declinedEmail,
        'password' => Hash::make('secret123'),
        'status' => AgentRequest::STATUS_REJECTED,
    ]);

    $this->post('/login', [
        'email' => $declinedEmail,
        'password' => 'secret123',
    ])->assertSessionHasErrors('email');

    expect(session('errors')->first('email'))->toContain('declined');
    $this->assertGuest();
});

test('sub-admin and non-admin roles cannot access or approve agent requests', function (string $role) {
    $actor = User::factory()->create(['role' => $role, 'is_active' => true]);
    $agentRequest = AgentRequest::create([
        'name' => 'Test Applicant',
        'email' => uniqueTestEmail('applicant'),
        'password' => Hash::make('secret123'),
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
})->with([
    'sub-admin' => 'SUB-ADMIN',
    'agent' => 'AGENT',
    'team' => 'TEAM',
    'marketer' => 'MARKETER',
]);

test('admin can open signed review link from email and approve agent who can then login', function () {
    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'email' => uniqueTestEmail('bossadmin'),
        'is_active' => true,
    ]);

    $applicantEmail = uniqueTestEmail('anita.verma');

    Mail::fake();

    $this->post('/register', [
        'name' => 'Anita Verma',
        'email' => $applicantEmail,
        'password' => 'agentpass123',
        'password_confirmation' => 'agentpass123',
    ])->assertRedirect(route('login', absolute: false));

    $reviewUrl = null;
    Mail::assertSent(AgentApprovalRequestMail::class, function (AgentApprovalRequestMail $mail) use (&$reviewUrl, $admin) {
        if ($mail->hasTo($admin->email)) {
            $reviewUrl = $mail->reviewUrl;

            return true;
        }

        return false;
    });

    expect($reviewUrl)->not->toBeNull();

    // Tampered token or unsigned route must be forbidden
    $agentRequest = AgentRequest::where('email', $applicantEmail)->firstOrFail();
    $this->actingAs($admin)
        ->get(route('admin.agent-requests.review', ['agentRequest' => $agentRequest->id, 'token' => 'invalid']))
        ->assertForbidden();

    // Valid signed review link loads confirmation screen
    $this->actingAs($admin)
        ->get($reviewUrl)
        ->assertSuccessful()
        ->assertSee('Anita Verma')
        ->assertSee($applicantEmail);

    // Admin approves
    $this->actingAs($admin)
        ->post(route('admin.agent-requests.approve', $agentRequest))
        ->assertRedirect(route('admin.agent-requests.index'));

    $agentRequest->refresh();
    expect($agentRequest->status)->toBe(AgentRequest::STATUS_APPROVED);
    expect($agentRequest->reviewed_by)->toBe($admin->id);

    $agent = User::where('email', $applicantEmail)->first();
    expect($agent)->not->toBeNull();
    expect(strtoupper((string) $agent->role))->toBe('AGENT');
    expect($agent->is_active)->toBeTrue();
    expect($agent->agent_code)->toStartWith('AGT-');

    Mail::assertSent(AgentApprovedMail::class, function (AgentApprovedMail $mail) use ($agent) {
        return $mail->hasTo($agent->email) && $mail->agent->id === $agent->id;
    });

    // Double approval is safely rejected
    $this->actingAs($admin)
        ->post(route('admin.agent-requests.approve', $agentRequest))
        ->assertRedirect(route('admin.agent-requests.index'))
        ->assertSessionHas('error');

    // Logout admin and log in as newly approved agent with chosen password
    $this->post('/logout');

    $loginResponse = $this->post('/login', [
        'email' => $applicantEmail,
        'password' => 'agentpass123',
    ]);

    $this->assertAuthenticatedAs($agent);
    $loginResponse->assertRedirect(route('agent.dashboard', absolute: false));
});

test('admin can reject pending request and applicant receives rejection email without user creation', function () {
    $admin = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
    $rejectEmail = uniqueTestEmail('rejectme');

    $agentRequest = AgentRequest::create([
        'name' => 'Rejected User',
        'email' => $rejectEmail,
        'password' => Hash::make('secret123'),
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
    expect($agentRequest->rejection_reason)->toBe('Incomplete business details');
    expect(User::where('email', $rejectEmail)->exists())->toBeFalse();

    Mail::assertSent(AgentRejectedMail::class, function (AgentRejectedMail $mail) use ($rejectEmail) {
        return $mail->hasTo($rejectEmail);
    });
});

test('configured extra admin approval email receives notification', function () {
    $admin = User::factory()->create([
        'role' => 'ADMIN',
        'email' => uniqueTestEmail('primaryadmin', 'easytax.live'),
        'is_active' => true,
    ]);
    $extraAdminEmail = uniqueTestEmail('extra.admin');
    $applicantEmail = uniqueTestEmail('karan.mehta');

    $this->actingAs($admin)
        ->post(route('admin.agent-requests.settings'), [
            'agent_approval_admin_email' => $extraAdminEmail,
        ])
        ->assertRedirect(route('admin.agent-requests.index'));

    expect(Setting::get('agent_approval_admin_email'))->toBe($extraAdminEmail);

    $this->post('/logout');
    Mail::fake();

    $this->post('/register', [
        'name' => 'Karan Mehta',
        'email' => $applicantEmail,
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
    ])->assertRedirect(route('login', absolute: false));

    Mail::assertSent(AgentApprovalRequestMail::class, function (AgentApprovalRequestMail $mail) use ($extraAdminEmail) {
        return $mail->hasTo($extraAdminEmail);
    });
});
