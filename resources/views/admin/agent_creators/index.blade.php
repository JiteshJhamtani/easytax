@extends('layouts.admin')

@section('title', 'Agent Creators | EasyTax')

@section('content')
<div class="container-fluid px-4 py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap: 1rem;">
        <div>
            <h3 class="font-weight-bold text-dark mb-1">Agent Creators (Add-Agent Staff)</h3>
            <p class="text-muted mb-0">Users with this role only see an <strong>Add Agent</strong> page—passwords are auto-generated and sent straight to the new agent's email.</p>
        </div>
        <a href="{{ route('admin.agent-creators.create') }}" class="btn btn-primary font-weight-bold shadow-sm" style="border-radius: 8px;">
            <i class="fas fa-plus mr-1"></i> Add Agent Creator
        </a>
    </div>

    @if(session('success'))
        <div class="alert alert-success shadow-sm" style="border-radius: 8px;">{{ session('success') }}</div>
    @endif

    @if(session('error'))
        <div class="alert alert-danger shadow-sm" style="border-radius: 8px;">{{ session('error') }}</div>
    @endif

    @if($errors->any())
        <div class="alert alert-danger shadow-sm" style="border-radius: 8px;">
            <ul class="mb-0 pl-3">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- SMTP Test Card --}}
    <div class="card border-0 shadow-sm mb-4" style="border-radius: 12px;">
        <div class="card-body d-flex flex-wrap justify-content-between align-items-center" style="gap: 1rem;">
            <div class="small text-muted">
                <strong>SMTP Mailer:</strong> {{ config('mail.default') }}
                ({{ config('mail.mailers.smtp.host') }}:{{ config('mail.mailers.smtp.port') }},
                From: {{ config('mail.from.address') }})
            </div>
            <form action="{{ route('admin.agent-creators.test-email') }}" method="POST" class="form-inline" style="gap: 0.5rem;">
                @csrf
                <input type="email"
                       name="test_email"
                       value="{{ old('test_email', $defaultTestEmail) }}"
                       required
                       placeholder="Test recipient Gmail..."
                       class="form-control form-control-sm"
                       style="min-width: 240px; border-radius: 6px;">
                <button type="submit" class="btn btn-sm btn-outline-primary font-weight-bold" style="border-radius: 6px;">
                    <i class="fas fa-paper-plane mr-1"></i> Send Test Email
                </button>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm" style="border-radius: 12px; overflow: hidden;">
        <div class="table-responsive">
            <table class="responsive-card-table table table-hover mb-0">
                <thead style="background: #f8fafc;">
                    <tr>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3 pl-4">#</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Name &amp; Email</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Agents Added</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Status</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3 pr-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($creators as $creator)
                        <tr>
                            <td class="align-middle pl-4 text-muted font-weight-bold">#{{ $creator->id }}</td>
                            <td class="align-middle">
                                <div class="font-weight-bold text-dark">{{ $creator->name }}</div>
                                <div class="small text-muted">{{ $creator->email }}</div>
                            </td>
                            <td class="align-middle font-weight-bold text-dark">{{ $creator->created_agents_count }}</td>
                            <td class="align-middle">
                                @if($creator->is_active)
                                    <span class="badge badge-success px-2 py-1">Active</span>
                                @else
                                    <span class="badge badge-danger px-2 py-1">Suspended</span>
                                @endif
                            </td>
                            <td class="align-middle text-right pr-4">
                                <form action="{{ route('admin.agent-creators.toggle-status', $creator) }}" method="POST" class="d-inline">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="btn btn-sm {{ $creator->is_active ? 'btn-outline-warning' : 'btn-outline-success' }} mr-1" title="{{ $creator->is_active ? 'Suspend' : 'Activate' }}">
                                        <i class="fas {{ $creator->is_active ? 'fa-ban' : 'fa-check' }}"></i>
                                    </button>
                                </form>
                                <a href="{{ route('admin.agent-creators.edit', $creator) }}" class="btn btn-sm btn-outline-primary mr-1" title="Edit">
                                    <i class="fas fa-edit"></i>
                                </a>
                                <form action="{{ route('admin.agent-creators.destroy', $creator) }}" method="POST" class="d-inline no-loader" onsubmit="event.preventDefault(); window.dispatchEvent(new CustomEvent('confirm-action', { detail: { form: this, title: 'Delete Agent Creator?', message: 'Are you sure you want to remove this Agent Creator user?' } }));">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center py-5 text-muted">No Agent Creator accounts yet. Click "Add Agent Creator" to create one.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($creators->hasPages())
            <div class="card-footer bg-white border-top">
                {{ $creators->links() }}
            </div>
        @endif
    </div>
</div>
@endsection
