@php
    $trackKey = $track['type'] === 'single'
        ? 'service-'.$track['service_id'].'-'.$track['period_type']
        : 'gift-'.$track['milestones'][0]['id'];
@endphp
<article wire:key="reward-track-{{ $trackKey }}" aria-labelledby="reward-track-name-{{ $trackKey }}"
    class="min-w-0 rounded-2xl border border-solid border-slate-200 bg-white px-4 py-4 shadow-sm sm:px-7">
<div class="flex items-start justify-between gap-4">
    <div class="min-w-0">
        <p class="m-0 text-xs font-bold uppercase tracking-wide text-slate-500">
            {{ $track['period_type'] === 'session' ? 'This session' : ucfirst($track['period_type']) }} &bull; {{ $track['period_range'] }}
        </p>
        <h3 id="reward-track-name-{{ $trackKey }}" class="m-0 mt-1 text-base font-bold text-slate-900">
            {{ $track['type'] === 'single' ? $track['service_name'] : $track['milestones'][0]['name'] }}
        </h3>
        @if ($track['type'] === 'multi')
            <p class="m-0 mt-1 text-xs text-slate-600">Combined services</p>
        @endif
    </div>
    <div class="shrink-0 text-right">
        <p class="m-0 text-3xl font-bold leading-none tabular-nums text-slate-900 sm:text-4xl">{{ number_format($track['agent_count']) }}</p>
        <p class="m-0 mt-1 text-xs text-slate-600">Completed</p>
    </div>
</div>

<ol aria-label="Reward milestones" class="-mx-1 mb-0 mt-4 flex min-w-0 list-none overflow-x-auto p-1 pb-2">
    @foreach ($track['milestones'] as $gift)
        @php
            $isNext = $gift['id'] === ($track['next_milestone']['id'] ?? null);
            $status = $gift['unlocked'] ? 'Achieved' : ($isNext ? 'Next reward' : 'Upcoming');
            $followingTarget = $track['milestones'][$loop->index + 1]['min_count'] ?? $gift['min_count'];
            $segmentProgress = $followingTarget === $gift['min_count']
                ? ($gift['unlocked'] ? 100 : 0)
                : round(100 * max(0, min(1, ($track['agent_count'] - $gift['min_count']) / ($followingTarget - $gift['min_count']))));
        @endphp
        <li wire:key="reward-marker-{{ $gift['id'] }}" @if ($isNext) aria-current="step" @endif
            class="relative flex min-w-16 flex-1 flex-col items-center gap-2">
            @unless ($loop->last)
                <span aria-hidden="true" class="pointer-events-none absolute left-1/2 top-[21px] h-2 w-full bg-emerald-50">
                    <span class="block h-full bg-emerald-500" style="width: {{ $segmentProgress }}%"></span>
                </span>
            @endunless

            @php
                $markerClasses = 'relative z-10 grid h-[50px] w-[50px] shrink-0 place-items-center rounded-full border-2 border-solid text-emerald-800 '
                    .($gift['unlocked'] ? 'border-emerald-700 bg-emerald-100' : ($isNext ? 'border-emerald-600 bg-emerald-50' : 'border-emerald-200 bg-white'));
                $description = $gift['name'].' — '.number_format($gift['min_count']).' completed — '.$status;
            @endphp
            <button type="button" popovertarget="reward-preview-{{ $gift['id'] }}" aria-label="{{ $description }}"
                class="{{ $markerClasses }} focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-700">
                @if ($gift['thumbnail_url'])
                    <img src="{{ $gift['thumbnail_url'] }}" alt="" width="32" height="32" loading="lazy" decoding="async" class="h-8 w-8 rounded-full object-cover">
                @else
                    <i class="fas fa-gift" aria-hidden="true"></i>
                @endif
            </button>

            <div id="reward-preview-{{ $gift['id'] }}" popover="auto" data-gift-preview
                aria-labelledby="reward-preview-name-{{ $gift['id'] }}"
                class="fixed inset-auto m-0 hidden w-[min(17rem,calc(100vw-1rem))] overflow-y-auto rounded-2xl border border-solid border-slate-200 bg-white p-4 text-slate-900 shadow-xl [&:popover-open]:block">
                @if ($gift['image_url'])
                    <a href="{{ $gift['image_url'] }}" target="_blank" rel="noopener" aria-label="Open full gift image in a new tab"
                        class="mb-3 block aspect-video overflow-hidden rounded-lg bg-slate-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-700">
                        <img wire:ignore wire:key="preview-image-{{ md5($gift['image_url']) }}-{{ $gift['id'] }}"
                            data-src="{{ $gift['image_url'] }}" alt="" decoding="async" class="h-full w-full object-contain">
                    </a>
                @endif
                <h4 id="reward-preview-name-{{ $gift['id'] }}" class="m-0 text-base font-bold leading-snug text-slate-900">{{ $gift['name'] }}</h4>
                <dl class="m-0 mt-3 space-y-1.5 text-sm">
                    <div class="flex justify-between gap-2">
                        <dt class="font-normal text-slate-600">Target</dt>
                        <dd class="m-0 font-semibold tabular-nums">{{ number_format($gift['min_count']) }}</dd>
                    </div>
                    <div class="flex justify-between gap-2">
                        <dt class="font-normal text-slate-600">Your count</dt>
                        <dd class="m-0 font-semibold tabular-nums">{{ number_format($track['agent_count']) }}</dd>
                    </div>
                </dl>
                @if ($track['type'] === 'multi')
                    @foreach ($gift['condition_groups'] as $conditions)
                        <div class="mt-2 text-xs text-slate-600">
                            @if (count($gift['condition_groups']) > 1)
                                <p class="m-0 font-semibold">Option {{ $loop->iteration }}</p>
                            @endif
                            @foreach ($conditions as $condition)
                                <p class="m-0 flex justify-between gap-2">
                                    <span>{{ $condition['service_name'] }}</span>
                                    <span class="shrink-0 tabular-nums">
                                        {{ number_format($condition['agent_count']) }} / {{ number_format($condition['min_count']) }}
                                    </span>
                                </p>
                            @endforeach
                        </div>
                    @endforeach
                @endif
                @if ($gift['unlocked'])
                    <p class="m-0 mt-3 text-sm font-bold text-emerald-800"><i class="fas fa-check" aria-hidden="true"></i> Unlocked</p>
                @else
                    <p class="m-0 mt-3 text-sm font-semibold text-slate-700">{{ number_format($gift['needed']) }} more to unlock</p>
                @endif
            </div>
            @if ($gift['unlocked'])
                <i class="fas fa-check absolute left-1/2 top-0 z-20 ml-3 rounded-full bg-emerald-700 p-0.5 text-[9px] text-white" aria-hidden="true"></i>
            @endif
            <span class="text-sm font-bold tabular-nums text-emerald-800" aria-hidden="true">{{ number_format($gift['min_count']) }}</span>
        </li>
    @endforeach
</ol>

<div class="mt-3 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-2 text-sm">
    @if ($track['next_milestone'])
        <p class="m-0 text-slate-600">
            <span class="mr-1 inline-block rounded-full bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-800">{{ number_format($track['next_milestone']['needed']) }} more</span>
            to unlock <strong class="text-slate-800">{{ $track['next_milestone']['name'] }}</strong>
        </p>
    @else
        <p class="m-0 font-semibold text-emerald-800">All milestones on this track achieved</p>
    @endif
</div>
</article>
