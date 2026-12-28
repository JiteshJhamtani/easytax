@extends('layouts.agent')

@section('title', 'Services | EasyTax Agent Portal')

@section('css')
    <link rel="stylesheet" href="{{ asset('assets/css/service-catalogue.css') }}?v={{ filemtime(public_path('assets/css/service-catalogue.css')) }}">
@endsection

@section('content')
@php
    use App\Services\ServiceCatalogue;
@endphp
<div class="catalogue">
    <header class="catalogue-header">
        <h1>Services</h1>
        @if(! $onlyNew)
            <details class="catalogue-shortcuts">
                <summary><i class="fas fa-bolt" aria-hidden="true"></i> Filing shortcuts <i class="fas fa-chevron-down" aria-hidden="true"></i></summary>
                <div class="catalogue-menu">
                    <div class="row pt-3">
                        <div class="col-md-5">
                            <h2 class="h6">Choose a company type</h2>
                            @foreach(['private-limited-company-registration'=>'Private limited company','llp-registration'=>'Limited liability partnership','opc-registration'=>'One person company'] as $slug=>$name)
                                @if(isset($shortcuts[$slug]))<a class="d-block py-1" href="{{ route('services.show',$slug) }}">{{ $name }}</a>@endif
                            @endforeach
                            @if(in_array('foreign-company',$specialists,true))
                                <a class="d-block py-1" href="{{ route('services.show','catalog-foreign-company') }}">Foreign company review</a>
                            @endif
                        </div>
                        <div class="col-md-7">
                            <h2 class="h6">Assisted returns</h2>
                            @if(isset($shortcuts['itr-filing']))
                                @foreach(ServiceCatalogue::INCOME_PATHS as $key=>[$name])
                                    <a class="catalogue-path" href="{{ route('services.show',['slug'=>'itr-filing','income'=>$key]) }}">{{ $name }}</a>
                                @endforeach
                            @endif
                            @if(isset($shortcuts['gst-return-filing']))
                                <p>Solopreneurs can also <a href="{{ route('services.show','gst-return-filing') }}">file GST separately</a>.</p>
                            @endif
                            @if(in_array('tax-audit',$specialists,true))
                                <p>Need a separate audit? <a href="{{ route('services.show','catalog-tax-audit') }}">Request a tax audit</a></p>
                            @endif
                            <a href="https://easytax.live/services/file-itr-yourself-diy" target="_blank" rel="noopener noreferrer">File ITR yourself</a>
                            · <a href="https://easytax.live/services/upload-form-16" target="_blank" rel="noopener noreferrer">Upload Form 16 on EasyTax</a>
                        </div>
                    </div>
                </div>
            </details>
        @endif
        @if($specialists)
            <a href="{{ route('agent.reviews.index') }}"><i class="fas fa-inbox" aria-hidden="true"></i> Specialist quotes</a>
        @endif
    </header>

    <form id="service-search" role="search" action="{{ route('services.index') }}" method="get">
        @if($onlyNew)<input type="hidden" name="catalogue" value="new">@endif
        <div class="catalogue-controls">
            <label class="catalogue-query">
                <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" name="q" maxlength="100" autocomplete="off" enterkeyhint="search"
                       aria-label="Search services by name or need" aria-controls="service-results" aria-keyshortcuts="/"
                       value="{{ $filters['q'] ?? '' }}" placeholder="Search by name, keyword or need">
                <kbd aria-hidden="true">/</kbd>
            </label>
            @foreach(['type' => ['Service type', 'All types', ServiceCatalogue::TYPES], 'fee' => ['Starting fee', 'Any fee', ServiceCatalogue::FEES]] as $field => [$label, $default, $options])
                <label class="catalogue-select">
                    <span>{{ $label }}</span>
                    <select name="{{ $field }}" aria-controls="service-results">
                        <option value="">{{ $default }}</option>
                        @foreach($options as $key => $option)
                            <option value="{{ $key }}" @selected(($filters[$field] ?? '') === $key)>{{ $option }}</option>
                        @endforeach
                    </select>
                    <i class="fas fa-chevron-down" aria-hidden="true"></i>
                </label>
            @endforeach
        </div>
        <fieldset class="catalogue-categories">
            <legend class="sr-only">Service category</legend>
            @foreach(['' => ['All', 'border-all']] + ServiceCatalogue::CATEGORIES as $key => [$name, $icon])
                <label>
                    <input class="sr-only" type="radio" name="category" value="{{ $key }}" aria-controls="service-results" @checked(($filters['category'] ?? '') === $key)>
                    <span><i class="fas fa-{{ $icon }}" aria-hidden="true"></i>{{ $name }}</span>
                </label>
            @endforeach
        </fieldset>
    </form>
    <p id="service-error" role="alert" hidden>Couldn’t update the results. <a href="{{ route('services.index', $filters) }}">Reload services</a></p>
    <div class="catalogue-list">
        <label class="catalogue-sort">
            <i class="fas fa-arrow-down-wide-short" aria-hidden="true"></i>
            <span class="sr-only">Sort by</span>
            <select name="sort" form="service-search" aria-controls="service-results">
                <option value="">Relevance</option>
                @foreach(ServiceCatalogue::SORTS as $key => $name)
                    <option value="{{ $key }}" @selected(($filters['sort'] ?? '') === $key)>{{ $name }}</option>
                @endforeach
            </select>
        </label>
        <div id="service-status" class="sr-only" role="status"></div>
        <div id="service-results" aria-busy="false" tabindex="-1">
            @include('front.pages.services.results')
        </div>
    </div>
</div>
@endsection

@section('js')
    <script src="{{ asset('assets/js/service-catalogue.js') }}?v={{ filemtime(public_path('assets/js/service-catalogue.js')) }}"></script>
@endsection
