<?php

use App\Services\AgentDashboardService;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public string $sessionLabel;

    public function render(): View
    {
        $agent = auth()->user();
        abort_unless($agent?->isParentAgent() && $agent->isActive(), 403);

        return $this->view([
            'tracks' => app(AgentDashboardService::class)->getMilestoneGroups($agent->id, $this->sessionLabel),
        ]);
    }
};
?>

<section wire:poll.30s.visible aria-labelledby="gift-milestones-heading" class="mb-4 mt-5 min-w-0">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 id="gift-milestones-heading" class="m-0 text-lg font-bold text-slate-900 sm:text-xl">Gift Milestones</h2>
        @if ($tracks)
            <a href="{{ route('agent.gifts', ['session' => $sessionLabel]) }}" class="text-sm font-semibold text-emerald-800 underline hover:text-emerald-900">View all rewards</a>
        @endif
    </div>

    <div class="grid min-w-0 gap-3">
        @forelse ($tracks as $track)
            @include('agent.partials.gift-timeline-single', ['track' => $track])
        @empty
            <p class="m-0 rounded-xl bg-white px-4 py-3 text-sm text-slate-600">There are no active gift milestones right now.</p>
        @endforelse
    </div>
</section>
