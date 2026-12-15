@extends('layouts.admin')
@section('title', 'My Assigned Tasks | EasyTax')

@section('css')
    <style>
        /* ── PAGE HEADER ── */
        .page-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; }
        .page-title { font-size: 1.5rem; font-weight: 800; color: var(--slate-dark); margin: 0 0 0.25rem 0; letter-spacing: -0.02em; }
        .page-subtitle { font-size: 0.9rem; color: var(--text-muted); margin: 0; }

        /* ── KPI CARDS ── */
        .kpi-card {
            display: flex; align-items: center; padding: 1.25rem 1.5rem; border-radius: 16px;
            background: var(--surface); border: 1px solid var(--border); box-shadow: 0 4px 12px rgba(0,0,0,0.02);
            transition: transform 0.2s, box-shadow 0.2s; height: 100%;
        }
        .kpi-card:hover { transform: translateY(-3px); box-shadow: 0 8px 24px rgba(0,0,0,0.06); }
        .kpi-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.2rem; flex-shrink: 0; margin-right: 1rem; }
        .kpi-body { flex: 1; }
        .kpi-value { font-size: 1.3rem; font-weight: 800; color: var(--slate-dark); line-height: 1.2; }
        .kpi-label { font-size: 0.7rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.05em; margin-top: 4px; }

        .kpi-blue   .kpi-icon { background: #dbeafe; color: #2563eb; } 
        .kpi-orange .kpi-icon { background: #fff7ed; color: #ea580c; }
        .kpi-green  .kpi-icon { background: #dcfce7; color: #16a34a; }

        /* ── DATA TABLE CARD ── */
        .table-card { background: var(--surface); border-radius: 16px; border: 1px solid var(--border); overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.02); }
        table.dataTable { border-collapse: collapse !important; width: 100% !important; margin-bottom: 1rem !important; border-bottom: 1px solid var(--border); }
        table.dataTable thead th { background: #f8fafc; color: var(--text-muted); font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 2px solid var(--border) !important; border-top: none !important; padding: 1rem;  }
        table.dataTable tbody td { padding: 1rem; vertical-align: middle; color: var(--text); font-size: 0.9rem; border-bottom: 1px solid var(--ink-100); }
        table.dataTable tbody tr:hover { background: #f8fafc; }

        .btn-custom-view { background-color: #ff6b00; border-color: #ff6b00; color: #ffffff; }
        .btn-custom-view:hover { background-color: #e56000; border-color: #e56000; color: #ffffff; }
    </style>
@endsection

@section('content')
    <div class="page-header">
        <div>
            <h1 class="page-title">💼 My Assigned Applications</h1>
            <p class="page-subtitle">Process and update your assigned applications.</p>
        </div>
        <div class="d-flex align-items-center" style="gap: 1rem;">
            <x-session-switcher :sessions="$sessions" :current-session-label="$currentSessionLabel" />
            <span class="badge px-3 py-2" style="background-color: #dbeafe; color: #1e40af; border-radius: 50px; font-size: 0.8rem; font-weight: 700;">
                <i class="fas fa-headset mr-1"></i> Support Helpline: +91 77259 81022
            </span>
        </div>
    </div>
  
    {{-- METRICS ROW (Calculated directly from their assigned tasks) --}}
    <div class="row mb-4">
        <div class="col-lg-4 col-md-6 mb-3 mb-lg-0">  
            <div class="kpi-card kpi-blue">
                <div class="kpi-icon"><i class="fas fa-layer-group"></i></div>
                <div class="kpi-body">
                    <div class="kpi-value">{{ $totals->assigned }}</div>
                    <div class="kpi-label">Total Assigned</div>
                </div>
            </div>
        </div>
        <div class="col-lg-4 col-md-6 mb-3 mb-lg-0">
            <div class="kpi-card kpi-orange">
                <div class="kpi-icon"><i class="fas fa-spinner"></i></div>
                <div class="kpi-body">
                    <div class="kpi-value">
                        {{ $totals->active }}
                    </div>
                    <div class="kpi-label">Active / Pending</div>
                </div>
            </div>
        </div>
        <div class="col-lg-4 col-md-6 mb-3 mb-md-0">
            <div class="kpi-card kpi-green">
                <div class="kpi-icon"><i class="fas fa-check-circle"></i></div>
                <div class="kpi-body">
                    <div class="kpi-value">
                        {{ $totals->completed }}
                    </div>
                    <div class="kpi-label">Completed</div>
                </div>
            </div>
        </div>
    </div>

    <div class="table-card p-3">
        <form method="GET" action="{{ route('team.dashboard') }}" class="d-flex flex-wrap align-items-center justify-content-between mb-3">
            <input type="hidden" name="session" value="{{ $currentSessionLabel }}">
            <input type="hidden" name="sort" value="{{ $sort }}">
            <input type="hidden" name="direction" value="{{ $direction }}">
            <label class="mb-2">Show
                <select name="per_page" class="custom-select custom-select-sm w-auto" onchange="this.form.requestSubmit()">
                    @foreach ([10, 25, 50, 100] as $size)
                        <option value="{{ $size }}" @selected($applications->perPage() === $size)>{{ $size }}</option>
                    @endforeach
                </select> entries
            </label>
            <div class="d-flex align-items-center mb-2">
                <input type="search" name="search" aria-label="Search applications" placeholder="Search applications" maxlength="255" value="{{ $search }}" class="form-control form-control-sm mr-2">
                <button class="btn btn-sm btn-outline-secondary" type="submit">Search</button>
            </div>
        </form>
        <table id="teamTable" class="responsive-card-table table dataTable w-100">
           <thead>
                <tr>
                    @foreach (['id' => 'App ID', 'service' => 'Service Type', 'status' => 'Status', 'date' => 'Date Assigned'] as $column => $label)
                        <th scope="col" @if ($sort === $column) aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                            <a href="{{ request()->fullUrlWithQuery(['sort' => $column, 'direction' => $sort === $column && $direction === 'asc' ? 'desc' : 'asc', 'page' => 1]) }}">
                                {{ $label }} @if ($sort === $column)<span aria-hidden="true">{{ $direction === 'asc' ? '↑' : '↓' }}</span>@endif
                            </a>
                        </th>
                    @endforeach
                    <th class="text-right">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($applications as $app)
                <tr>
                    <td class="font-weight-bold text-muted">#{{ $app->id }}</td>
                    <td class="font-weight-bold text-dark">{{ $app->service_name ?? 'Unknown Service' }}</td>
                    <td>
                        @php 
                            $status = strtolower($app->status_text ?? 'unknown');
                            $badgeClass = match($status) {
                                'completed' => 'badge-success',
                                'in_progress', 'processing' => 'badge-info',
                                'rejected' => 'badge-danger',
                                default => 'badge-warning'
                            };
                        @endphp
                        <span class="badge {{ $badgeClass }} px-2 py-1 text-uppercase">{{ str_replace('_', ' ', $status) }}</span>
                    </td>
                    <td class="text-muted">{{ $app->updated_at->format('d M, Y') }}</td>
                    <td class="text-right">
                        <a href="{{ route('team.applications.show', $app->id) }}" class="btn btn-sm btn-custom-view shadow-sm" style="border-radius: 6px; font-weight: 600;">
                            view </i>
                        </a>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="5" class="text-center text-muted py-4">
                        <i class="fas fa-inbox fa-2x mb-2 text-light"></i><br>
                        {{ $search !== '' ? 'No matching applications found.' : 'You have no assigned tasks at the moment! 🎉' }}
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
        <div class="d-flex flex-wrap justify-content-between align-items-center">
            <span>Showing {{ $applications->firstItem() ?? 0 }} to {{ $applications->lastItem() ?? 0 }} of {{ $applications->total() }} entries</span>
            {{ $applications->links('pagination::bootstrap-4') }}
        </div>
    </div>
@endsection
