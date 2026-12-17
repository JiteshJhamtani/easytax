@extends('layouts.agent')

@section('title', 'Agent Workspace | EasyTax')

@section('content')
    <div class="dashboard-container">

        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap" style="gap: 1rem;">
            <div>
                <h1 class="font-weight-bold text-dark m-0" style="font-size: 1.25rem;">Workspace Overview</h1>
                <p class="text-muted small m-0 mt-1">Here is what's happening with your applications today.</p>
            </div>
            <div class="d-flex align-items-center" style="gap: 1rem;">
                <x-session-switcher :sessions="$sessions" :current-session-label="$currentSessionLabel" :native="true" />
                <a href="{{ route('services.index') }}" class="btn btn-primary shadow-sm" style="border-radius: 8px; font-weight: 600;">
                    <i class="fas fa-plus mr-2"></i> New Application
                </a>
            </div>
        </div>

        {{-- 1. KPI ROW (Using Blade Components) --}}
        <div class="kpi-section-wrapper mb-4">
            <h4 class="kpi-section-title">Application Funnels</h4>
            <div class="row kpi-row">
                <x-agent.kpi-card title="Total Applications" :value="$stats->total_applications ?? 0" icon="svg.kpi-total" />
                <x-agent.kpi-card title="Completed" :value="$stats->completed_applications ?? 0" icon="svg.kpi-completed" />
                <x-agent.kpi-card title="In Progress" :value="$stats->pending_applications ?? 0" icon="svg.kpi-progress" />
            </div>
        </div>

        {{-- 2. CHARTS SECTION --}}
        <div class="row mt-4 mb-4">
            <div class="col-lg-8 col-md-12 mb-4 mb-lg-0">
                <div class="card dashboard-card h-100 shadow-sm border-0" style="border-radius: 16px;">
                    <div class="card-header bg-white border-0 pt-4 pb-0 px-4">
                        <h3 class="card-title font-weight-bold text-dark" style="font-size: 1.1rem;">Application Velocity</h3>
                        <p class="text-muted small">Applications submitted over the last 6 months</p>
                    </div>
                    <div class="card-body px-4 pb-4">
                        <div class="chart-container" style="position:relative; height:280px; width:100%">
                            <canvas data-dashboard-chart id="velocityChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-4 col-md-12">
                <div class="card dashboard-card h-100 shadow-sm border-0" style="border-radius: 16px;">
                    <div class="card-header bg-white border-0 pt-4 pb-0 px-4">
                        <h3 class="card-title font-weight-bold text-dark" style="font-size: 1.1rem;">Overview</h3>
                        <p class="text-muted small">Current status breakdown</p>
                    </div>
                    <div class="card-body d-flex align-items-center justify-content-center px-4 pb-4">
                        <div class="chart-container" style="position:relative; height:220px; width:100%">
                            <canvas data-dashboard-chart id="statusChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        @unless ($isSubAgent)
            <livewire:agent.gift-milestones :session-label="$currentSessionLabel" />
        @endunless

        {{-- 4. RECENT APPLICATIONS TABLE --}}
        @include('agent.partials.recent-applications-table', ['recentApplications' => $recentApplications])

    </div>
@endsection

@section('css')
    @include('agent.partials.dashboard-css')
@stop

@section('js')
    @include('agent.partials.dashboard-js')
@stop
