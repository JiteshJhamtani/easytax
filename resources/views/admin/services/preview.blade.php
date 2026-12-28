@extends('layouts.admin')

@section('title', 'New service preview')

@section('css')
    <link rel="stylesheet" href="{{ asset('assets/css/service-preview.css') }}?v={{ filemtime(public_path('assets/css/service-preview.css')) }}">
@endsection

@section('content')
    <div class="service-preview">
        <a href="{{ route('admin.services.index') }}">← Services management</a>
        <div class="preview-heading">
            <div>
                <span class="preview-tag">Admin preview · {{ $catalogue->sum->count() }} service templates</span>
                <h1>{{ $service['name'] }}</h1>
            </div>
            <label>Switch service
                <select class="form-control" id="preview-switch">
                    @foreach ($catalogue as $group => $entries)
                        <optgroup label="{{ $group }}">
                            @foreach ($entries as $key => $entry)
                                <option value="{{ route('admin.services.preview', $key) }}" @selected($slug === $key)>{{ $entry['name'] }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </label>
        </div>
        <p>Use sample details only. The preview uses saved draft rates. Switching services clears unsaved changes.</p>
        @include('admin.services.partials.rate-card')
        <div class="preview-layout">
            <aside>
                <div class="preview-amount" aria-live="polite">
                    <span>Professional fee · {{ $service['unit'] === 'scope' ? 'selected work' : 'per '.$service['unit'] }}</span>
                    <strong id="preview-fee">
                        {{ $initial['fee'] === null ? 'Review required' : 'From ₹'.number_format($initial['fee'], fmod($initial['fee'], 1) ? 2 : 0) }}
                    </strong>
                    <span id="preview-reason">{{ $initial['reason'] }}</span>
                </div>
                <div class="preview-notes">
                    @if ($service['review'])
                        <p><b>Specialist approval required.</b></p>
                    @endif
                    @if ($service['pricing'])
                        <details class="preview-rates">
                            <summary>Compare draft fees</summary>
                            <dl>
                                @foreach ($service['fees'] ?? [] as $key => $fee)
                                    <dt>{{ $service['pricing'][$service['driver']]['options'][$key] }}</dt>
                                    <dd>₹{{ number_format($fee, fmod($fee, 1) ? 2 : 0) }}</dd>
                                @endforeach
                                @foreach ($service['bands'] ?? [] as $index => $band)
                                    <dt>
                                        {{ $band['label'] }}
                                        <small>
                                            @if ($index > 0)
                                                Above {{ number_format($service['bands'][$index - 1]['through']) }}
                                            @endif
                                            @if ($band['through'] !== null)
                                                up to {{ number_format($band['through']) }}
                                            @endif
                                        </small>
                                    </dt>
                                    <dd>₹{{ number_format($band['fee'], fmod($band['fee'], 1) ? 2 : 0) }}</dd>
                                @endforeach
                            </dl>
                        </details>
                    @endif
                    <p>{{ $service['note'] }}</p>
                    <p>Professional fees only. Review official fees and taxes separately before publishing.</p>
                    <details>
                        <summary>Research and price references</summary>
                        <p>Reviewed 26 December 2026</p>
                        <ul>
                            <li><a href="{{ $service['website'] }}" target="_blank" rel="noopener">EasyTax service page</a></li>
                            @foreach ($service['sources'] as $source)
                                <li><a href="{{ $source }}" target="_blank" rel="noopener">{{ parse_url($source, PHP_URL_HOST) }}</a></li>
                            @endforeach
                        </ul>
                    </details>
                </div>
            </aside>
            <div id="preview-fields" data-estimate="{{ route('admin.services.preview.estimate', $slug) }}"></div>
        </div>
        <script type="application/json" id="preview-schema">@json($schema)</script>
    </div>
@endsection

@section('js')
    @foreach (['intake-hindi', 'form-conditions', 'form-builder-controls', 'service-preview'] as $script)
        <script src="{{ asset("assets/js/{$script}.js") }}?v={{ filemtime(public_path("assets/js/{$script}.js")) }}"></script>
    @endforeach
@endsection
