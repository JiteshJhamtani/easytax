<?php

use App\Models\User;
use App\Services\DraftAttachments;
use App\Services\SystemHealth;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('private');
    Http::preventStrayRequests();
});

it('protects the health report', function (): void {
    $this->get(route('admin.system-health'))->assertRedirect();
    foreach (['AGENT', 'SUB-ADMIN'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route('admin.system-health'))->assertForbidden();
    }
    $this->get(route('admin.services.index'))->assertDontSee(route('admin.system-health'));
});

it('checks dependencies for full administrators without disclosing secrets or leaving files', function (string $role): void {
    config(['razorpay.key_id' => 'sensitive-id', 'razorpay.key_secret' => 'sensitive-secret', 'razorpay.webhook_secret' => 'sensitive-hook']);
    $this->actingAs(User::factory()->create(['role' => $role]))->get(route('admin.system-health'))
        ->assertOk()->assertSee('System Health')->assertSee('Run checks again')->assertDontSee('sensitive-')
        ->assertViewHas('checks', function (array $checks): bool {
            foreach (['Database', 'PHP runtime', 'Document uploads', 'Private storage', 'ZIP archives', 'PDF generation', 'Razorpay configuration', 'Form versions'] as $name) {
                expect($checks[$name]['status'])->toBe('Passed', $name);
            }
            expect($checks['Draft cleanup']['status'])->toBe('Review');

            return count($checks) === 11;
        });
    expect(Storage::disk('private')->allFiles())->toBeEmpty();
    Http::assertNothingSent();
})->with(['ADMIN', 'SUPER_ADMIN']);

it('isolates a failed check and shows missing credentials', function (): void {
    config(['razorpay.key_secret' => '']);
    $slug = array_key_first(config('service_forms'));
    Storage::disk('private')->put('form-builder/'.hash('sha256', $slug).'.json', 'bad-private-data');
    $checks = app(SystemHealth::class)->checks();
    expect($checks['Form versions']['status'])->toBe('Failed')
        ->and($checks['Razorpay configuration']['status'])->toBe('Review')
        ->and(json_encode($checks))->not->toContain('bad-private-data')
        ->and($checks['PDF generation']['status'])->toBe('Passed');
});

it('marks only successful hourly cleanups and detects stale runs', function (): void {
    $event = collect(app(Schedule::class)->events())->firstWhere('description', 'purge-expired-agent-draft-files');
    $event->run(app());
    $health = app(SystemHealth::class);
    expect($health->checks()['Draft cleanup']['status'])->toBe('Passed');
    $last = Cache::get(SystemHealth::CLEANUP_KEY);
    $this->travel(3)->hours();
    $this->mock(DraftAttachments::class)->shouldReceive('purge')->once()->andThrow(new RuntimeException('cleanup failed'));
    expect(fn () => $event->run(app()))->toThrow(RuntimeException::class)
        ->and(Cache::get(SystemHealth::CLEANUP_KEY))->toBe($last)
        ->and($health->checks()['Draft cleanup']['status'])->toBe('Review');
});
