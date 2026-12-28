<div data-service-page>
    <p class="catalogue-count" id="service-count">
        {{ $services->total() }} {{ $onlyNew ? 'new ' : '' }}{{ Str::plural('service', $services->total()) }}
        @if(isset($filters['q']))<span>for “{{ $filters['q'] }}”</span>@endif
        @if($onlyNew)
            <a class="ml-2" href="{{ route('services.index', array_diff_key($filters, ['catalogue' => true])) }}">Show all services</a>
        @endif
    </p>
    @if($services->count())
        <div class="catalogue-grid">
            @foreach($services as $service)
                @php
                    [$category, $icon] = \App\Services\ServiceCatalogue::CATEGORIES[$service->category] ?? ['Other', 'folder'];
                    $tool = $service->kind === 'tool';
                    $quote = $service->kind === 'quote';
                @endphp
                <article class="service-tile" data-category="{{ $service->category }}">
                    <div class="service-category">
                        <i class="fas fa-{{ $icon }}" aria-hidden="true"></i>
                        {{ $category }}
                    </div>
                    <h2>
                        <a href="{{ route('services.show', $service->slug) }}" @if($tool) target="_blank" rel="noopener noreferrer" @endif>
                            {{ $service->name }}
                        </a>
                    </h2>
                    <p>{{ $service->description }}</p>
                    <footer>
                        @if(! $quote && $service->price > 0)
                            <div><span>{{ $service->has_tiers ? 'Total fee from' : 'Total fee' }}</span><strong>{{ money($service->price) }}</strong></div>
                        @elseif(! $tool)
                            <span>{{ $quote ? 'Fee on review' : 'Calculated in form' }}</span>
                        @endif
                        <span class="service-action">
                            {{ $quote ? 'Request a quote' : ($tool ? 'Open tool' : 'Start application') }}
                            <i class="fas fa-{{ $tool ? 'arrow-up-right-from-square' : 'arrow-right' }}" aria-hidden="true"></i>
                        </span>
                    </footer>
                </article>
            @endforeach
        </div>
        @if($services->hasPages())
            <div class="catalogue-pages">{{ $services->links('pagination::bootstrap-4') }}</div>
        @endif
    @else
        <div class="catalogue-empty">
            <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
            <h2>No matching services</h2>
            <p>Try a shorter search or select a different category, service type or fee range.</p>
        </div>
    @endif
</div>
