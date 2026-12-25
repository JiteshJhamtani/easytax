<?php

use App\Models\Application;
use App\Models\GstReminder;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->freezeSecond();
    Http::preventStrayRequests();
    config(['services.msg91' => ['enabled' => false, 'key' => 'test', 'sender' => '917725981022', 'template' => 'test_gst', 'language' => 'en']]);
    $this->admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    $service = Service::where('slug', 'gst-registration')->first() ?? Service::factory()->create(['slug' => 'gst-registration']);
    $service->update(['whatsapp_number_field' => null]);
    $this->registration = Application::factory()->create(['service_id' => $service->id, 'payment_status' => 'PAID', 'form_data' => ['applicant_name' => 'Test Customer', 'mobile' => '9876543210']]);
    $this->registration->agent->update(['whatsapp_no' => '9876543211', 'name' => 'Test Agent']);
    $this->registration->update(['gst_whatsapp_consent' => ['granted' => true, 'phone' => '919876543210', 'recorded_at' => now()->toDateTimeString(), 'recorded_by' => $this->registration->agent_id]]);
    $this->registration->markAsCompleted();
    $this->reminder = GstReminder::where('application_id', $this->registration->id)->firstOrFail();
    $this->actingAs($this->admin);
});

it('shows the admin queue and schedules only once for GST registration', function (): void {
    $this->withoutVite();
    $this->get(route('admin.gst-reminders.index'))->assertOk()->assertSee('Test Customer')->assertSee('Sending disabled');
    $this->registration->markAsCompleted();
    expect($this->reminder->due_at->equalTo(now()->addDays(10)))->toBeTrue();
    $other = Application::factory()->create();
    $other->markAsCompleted();
    $this->assertDatabaseMissing('gst_reminders', ['application_id' => $other->id]);
    $this->actingAs($this->registration->agent)->get(route('admin.gst-reminders.index'))->assertForbidden();
});

it('requires consent and credentials then submits once at ten days', function (): void {
    Http::fake(['*' => Http::response(['status' => 'success', 'hasError' => false, 'request_id' => 'ref'])]);
    expect($this->reminder->status)->toBe('scheduled')
        ->and($this->reminder->confirmed_by)->toBe($this->registration->agent_id);
    $this->post('/admin/gst-reminders/'.$this->reminder->id.'/confirm')->assertStatus(405);
    $this->travel(9)->days();
    config(['services.msg91.enabled' => true]);
    $this->artisan('gst:send-reminders')->assertSuccessful();
    $this->travel(1)->day();
    config(['services.msg91.key' => null]);
    $this->artisan('gst:send-reminders')->assertSuccessful();
    Http::assertNothingSent();
    config(['services.msg91.key' => 'test']);
    $this->artisan('gst:send-reminders')->assertSuccessful();
    $this->artisan('gst:send-reminders')->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        $target = $request['payload']['template']['to_and_components'][0];

        return $target['to'] === ['919876543210'] && $target['components']['body_2']['value'] === 'Test Agent' && $target['components']['body_3']['value'] === '+919876543211';
    });
    expect($this->reminder->refresh()->status)->toBe('accepted');
});

it('guards against invalid or stale sends', function (string $scenario, string $expected): void {
    Http::fake(['*' => Http::response([], 400)]);
    config(['services.msg91.enabled' => true]);
    match ($scenario) {
        'unconfirmed' => $this->registration->update(['gst_whatsapp_consent' => null]),
        'changed' => $this->registration->update(['customer_phone' => '9999999999']),
        'reopened' => $this->registration->update(['status' => 'IN_PROGRESS']),
        'stop' => $this->post(route('admin.gst-reminders.stop', $this->reminder))->assertRedirect(),
        default => null,
    };
    $this->travel($scenario === 'late' ? 11 : 10)->days();
    $this->artisan('gst:send-reminders')->assertSuccessful();
    $this->artisan('gst:send-reminders')->assertSuccessful();
    expect($this->reminder->refresh()->status)->toBe($expected);
    Http::assertSentCount($scenario === 'failure' ? 1 : 0);
})->with([['changed', 'skipped'], ['reopened', 'reopened'], ['late', 'expired'], ['stop', 'stopped'], ['unconfirmed', 'skipped'], ['failure', 'failed']]);

it('uses the direct customer and EasyTax contact and requires fresh consent after reopening', function (): void {
    $this->registration->update(['source' => 'WEBSITE_DIRECT', 'customer_phone' => '+91 99887 76655', 'customer_name' => 'Direct Customer']);
    expect($this->reminder->refresh()->variables())->toBe(['Direct Customer', 'EasyTax', '+917725981022']);
    $this->registration->update(['status' => 'IN_PROGRESS']);
    $this->travel(2)->days();
    $this->registration->markAsCompleted();
    expect($this->reminder->refresh()->status)->toBe('reopened')
        ->and($this->reminder->consented_phone)->toBe('919876543210')
        ->and($this->reminder->eligible())->toBeFalse();
});

it('holds an uncertain outcome for review without another attempt', function (): void {
    Http::fake(['*' => Http::failedConnection()]);
    config(['services.msg91.enabled' => true]);
    $this->travel(10)->days();
    $this->artisan('gst:send-reminders')->assertSuccessful();
    expect($this->reminder->refresh()->status)->toBe('review');
    $this->artisan('gst:send-reminders')->assertSuccessful();
    expect($this->reminder->refresh()->status)->toBe('review');
});

it('runs the dashboard completion and consent flow through day ten with a fake provider', function (): void {
    $this->withoutVite();
    Http::fake(['*' => Http::response(['status' => 'success', 'request_id' => 'DEMO-001'])]);
    $this->admin->update(['name' => 'Demo Administrator']);
    $registration = Application::factory()->create([
        'service_id' => $this->registration->service_id,
        'agent_id' => $this->registration->agent_id,
        'payment_status' => 'PAID',
        'status' => 'IN_PROGRESS',
        'gst_whatsapp_consent' => ['granted' => true, 'phone' => '919000000011', 'recorded_at' => now()->toDateTimeString(), 'recorded_by' => $this->registration->agent_id],
        'form_data' => ['applicant_name' => 'Demo GST Customer', 'mobile' => '9000000011'],
    ]);
    $this->reminder->delete();
    $page = route('admin.applications.show', $registration);
    $queue = route('admin.gst-reminders.index');
    $this->get($page)->assertOk()->assertSee('Mark Completed');
    $this->from($page)->patch(route('admin.applications.updateStatus', $registration), ['status' => 'COMPLETED'])->assertRedirect($page);
    $this->get($page)->assertOk()->assertSeeText('COMPLETED');
    $reminder = GstReminder::where('application_id', $registration->id)->sole();
    expect($reminder->due_at->equalTo(now()->addDays(10)))->toBeTrue();
    $this->get($queue)->assertOk()->assertSee('Demo GST Customer')->assertDontSee('Confirm consent');
    $this->get($queue)->assertOk()->assertSee('Scheduled');
    $this->travel(10)->days();
    config(['services.msg91.key' => null]);
    $this->artisan('gst:send-reminders')->assertSuccessful();
    Http::assertNothingSent();
    $this->get($queue)->assertOk()->assertSee('Sending disabled')->assertSee('Scheduled');
    config(['services.msg91.enabled' => true, 'services.msg91.key' => 'dummy-test-only']);
    $this->artisan('gst:send-reminders')->assertSuccessful();
    $this->artisan('gst:send-reminders')->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['payload']['template']['to_and_components'][0]['to'] === ['919000000011']
        && $request['payload']['template']['to_and_components'][0]['components']['body_1']['value'] === 'Demo GST Customer');
    $this->get($queue)->assertOk()->assertSee('Accepted')->assertSee('DEMO-001');
});

it('previews the three template variables without sending or confirming consent', function (): void {
    $this->withoutVite();
    Http::fake();
    $this->registration->update(['customer_name' => 'Demo <Shop>']);
    $url = route('admin.gst-reminders.index');
    $this->get($url)->assertOk()
        ->assertSee('Preview WhatsApp message for application '.$this->registration->id)
        ->assertSee('Dear Demo <Shop>,')->assertSee('Test Agent')->assertSee('+919876543211')
        ->assertSee('GST Return Filing Reminder')->assertSee('Stop Promotions');
    expect($this->reminder->refresh()->status)->toBe('scheduled');
    $this->registration->update(['customer_phone' => 'invalid']);
    $this->get($url)->assertSee('Preview unavailable.');
    $this->travel(11)->days();
    $this->get($url)->assertSee('Expired');
    Http::assertNothingSent();
});
