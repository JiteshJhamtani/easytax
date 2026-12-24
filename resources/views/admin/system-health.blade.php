@extends('layouts.admin')
@section('title', 'System Health')
@section('css')
<style>
    .health-report { max-width: 1024px; margin: 0 auto; padding: 12px 0 32px; color: var(--slate-dark); }
    .health-report header, .health-row, .health-summary { display:flex; align-items:center; gap:14px; }
    .health-report header { justify-content:space-between; flex-wrap:wrap; }
    .health-report h1 { font-size:clamp(24px,3vw,32px); font-weight:800; margin:0 0 4px; letter-spacing:-.04em; }
    .health-report p { color:#566579; margin:0; font-size:14px; line-height:1.6; }
    .health-report a { display:inline-flex; align-items:center; gap:9px; padding:12px 18px; background:var(--green-dark); border-radius:10px; color:#fff; font-weight:700; }
    .health-summary { margin:24px 0 16px; flex-wrap:wrap; gap:8px; }
    .health-list { background:var(--surface); border:1px solid var(--border); border-radius:16px; box-shadow:var(--shadow); }
    .health-row { padding:18px 20px; display:grid; grid-template-columns:minmax(150px,1fr) 3fr auto; }
    .health-row + .health-row { border-top:1px solid var(--border); }
    .health-row strong { font-size:15px; }
    .health-chip { border-radius:20px; padding:5px 12px; font-size:13px; font-weight:700; background:#e4f6ec; color:#0a6c43; white-space:nowrap; }
    .health-chip.Review { background:#fff3d6; color:#845100; }
    .health-chip.Failed { background:#ffebeb; color:#a11e32; }
    @media(max-width:800px) {
        .health-row { grid-template-columns:1fr auto; gap:6px; padding:16px; }
        .health-row p { grid-area:2/1/3/3; }
    }
</style>
@endsection
@section('content')
<section class="health-report">
    <header>
        <div>
            <h1>System Health</h1>
            <p>Checked {{ now()->format('d M Y, H:i:s T') }} · {{ app()->environment() }}</p>
        </div>
        <a href="{{ route('admin.system-health') }}"><i aria-hidden="true" class="fas fa-sync-alt"></i> Run checks again</a>
    </header>
    <div class="health-summary">
        @foreach(['Passed','Review','Failed'] as $status)
            <span class="health-chip {{ $status }}">{{ collect($checks)->where('status', $status)->count() }} {{ $status }}</span>
        @endforeach
    </div>
    <div class="health-list">
        @foreach($checks as $name => $check)
            <div class="health-row">
                <strong>{{ $name }}</strong>
                <p>{{ $check['detail'] }}</p>
                <span class="health-chip {{ $check['status'] }}">{{ $check['status'] }}</span>
            </div>
        @endforeach
    </div>
</section>
@endsection
