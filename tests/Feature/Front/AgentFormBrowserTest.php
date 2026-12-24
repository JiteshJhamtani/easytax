<?php

use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Symfony\Component\Process\Process;

it('renders every agent form offline at mobile and desktop widths and publishes its builder without price changes', function (): void {
    Http::preventStrayRequests();
    Storage::fake('private');
    $agent = User::factory()->create(['role' => 'AGENT', 'is_active' => true]);
    $admin = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
    config(['service_forms.itr-filing.documents' => [...config('service_forms.itr-filing.documents'), [
        'name' => 'sample_proof', 'label' => 'Sample proof', 'label_hi' => 'नमूना प्रमाण', 'required' => false, 'mimes' => ['pdf'], 'width' => 'full', 'max_mb' => 2,
        'when_field' => 'has_salary', 'when_values' => ['yes'], 'match' => 'any', 'conditions' => [['field' => 'has_capital_gains', 'values' => ['yes']]],
        'required_when' => [['field' => 'has_salary', 'values' => ['yes']], ['field' => 'has_capital_gains', 'values' => ['yes']]],
    ]]]);
    $this->travelTo(now()->setDate(2026, 12, 10));
    View::composer('front.pages.services.show', function (Illuminate\View\View $view): void {
        if ($view->getData()['service']->slug !== 'itr-filing') {
            return;
        }
        $view->with('giftMilestones', [[
            'period_type' => 'session', 'period_label' => 'Current session', 'period_range' => '2026-27 S1',
            'count' => 12, 'progress_pct' => 6,
            'milestones' => array_map(static fn (int $goal): array => [
                'name' => 'Gift '.$goal, 'min_count' => $goal, 'unlocked' => $goal <= 12,
                'needed' => max(0, $goal - 12), 'banner_url' => $goal === 200 ? null : asset('assets/images/fav.png'),
            ], [10, 15, 25, 50, 65, 85, 100, 150, 175, 200]),
        ]]);
    });
    $pages = [];
    $services = Service::where('active', true)->whereNotIn('slug', ['balance-sheet', 'project-report', 'testing'])->get()->keyBy('slug');
    expect($services)->toHaveCount(13);
    foreach ($services as $slug => $service) {
        $pages[$slug] = [
            'agent' => $this->actingAs($agent)->get(route('services.show', $slug))->assertOk()->getContent(),
            'builder' => $this->actingAs($admin)->get(route('admin.services.edit', $service))->assertOk()->getContent(),
        ];
    }
    $pages['itr-filing']['health'] = $this->actingAs($admin)->get(route('admin.system-health'))->assertOk()->getContent();
    $process = new Process(['node', __DIR__.'/agent-forms.cjs'], base_path());
    $process->setInput(json_encode($pages, JSON_THROW_ON_ERROR))->setTimeout(120)->run();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
    $schemas = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($schemas)->toHaveCount(13);
    foreach ($schemas as $slug => $schema) {
        $service = $services[$slug];
        $rules = $service->pricingRules()->get()->toArray();
        $this->actingAs($admin)->post(route('admin.services.form', $service), [
            'operation' => 'publish', 'form_schema' => $schema, 'revision' => 'initial', 'price' => 1, 'pricing_rules' => [['base_price' => 1]],
        ])->assertSessionHasNoErrors();
        expect($service->fresh()->price)->toEqual($service->price)->and($service->pricingRules()->get()->toArray())->toBe($rules);
    }
})->skip(! getenv('AGENT_BROWSER_PATH'), 'Requires local Playwright, AGENT_BROWSER_PATH and an isolated UAT catalog.');
