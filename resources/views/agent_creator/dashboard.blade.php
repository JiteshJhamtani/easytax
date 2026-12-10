@extends('layouts.agent_creator')

@section('title', 'Add Agent | EasyTax')

@section('content')
<div class="container-fluid px-0">
    <div class="mb-4">
        <h3 class="font-weight-bold text-dark mb-1">Add New Agent</h3>
        <p class="text-muted mb-0">Enter the agent's details below. Their User ID and auto-generated login password will be emailed directly to their Gmail.</p>
    </div>

    @if(session('success'))
        <div class="alert alert-success shadow-sm" style="border-radius: 8px;">{{ session('success') }}</div>
    @endif

    @if(session('warning'))
        <div class="alert alert-warning shadow-sm" style="border-radius: 8px;">{{ session('warning') }}</div>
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

    <div class="card border-0 shadow-sm mb-4" style="border-radius: 14px;">
        <div class="card-header bg-white border-bottom py-3 px-4">
            <h5 class="mb-0 font-weight-bold text-dark">
                <i class="fas fa-user-plus text-success mr-2"></i> Agent Details
            </h5>
        </div>
        <div class="card-body p-4">
            <form method="POST" action="{{ route('agent-creator.agents.store') }}">
                @csrf

                <div class="row">
                    <div class="col-md-6 form-group mb-3">
                        <label class="font-weight-bold small text-uppercase text-muted">Full Name <span class="text-danger">*</span></label>
                        <input type="text"
                               name="name"
                               value="{{ old('name') }}"
                               required
                               placeholder="e.g. Rahul Sharma"
                               class="form-control @error('name') is-invalid @enderror">
                    </div>

                    <div class="col-md-6 form-group mb-3">
                        <label class="font-weight-bold small text-uppercase text-muted">Email Address (Gmail) <span class="text-danger">*</span></label>
                        <input type="email"
                               name="email"
                               value="{{ old('email') }}"
                               required
                               placeholder="e.g. rahul@gmail.com"
                               class="form-control @error('email') is-invalid @enderror">
                    </div>

                    <div class="col-md-6 form-group mb-3">
                        <label class="font-weight-bold small text-uppercase text-muted">Mobile Number</label>
                        <input type="text"
                               name="mobile_number"
                               value="{{ old('mobile_number') }}"
                               placeholder="e.g. 9876543210"
                               class="form-control @error('mobile_number') is-invalid @enderror">
                    </div>

                    <div class="col-md-6 form-group mb-3">
                        <label class="font-weight-bold small text-uppercase text-muted">WhatsApp Number</label>
                        <input type="text"
                               name="whatsapp_no"
                               value="{{ old('whatsapp_no') }}"
                               placeholder="e.g. 9876543210"
                               class="form-control @error('whatsapp_no') is-invalid @enderror">
                    </div>

                    <div class="col-md-12 form-group mb-4">
                        <label class="font-weight-bold small text-uppercase text-muted">Address</label>
                        <textarea name="address"
                                  rows="2"
                                  placeholder="Optional address..."
                                  class="form-control @error('address') is-invalid @enderror">{{ old('address') }}</textarea>
                    </div>
                </div>

                <div class="d-flex flex-wrap justify-content-between align-items-center" style="gap: 1rem;">
                    <span class="small text-muted">
                        <i class="fas fa-lock text-success mr-1"></i> Password is generated automatically and sent only to the agent's email.
                    </span>
                    <button type="submit" class="btn btn-success font-weight-bold px-4 py-2" style="border-radius: 8px;">
                        <i class="fas fa-paper-plane mr-1"></i> Create Agent &amp; Send Credentials
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 shadow-sm" style="border-radius: 14px; overflow: hidden;">
        <div class="card-header bg-white border-bottom py-3 px-4">
            <h5 class="mb-0 font-weight-bold text-dark">
                <i class="fas fa-users text-primary mr-2"></i> Agents Added By You
            </h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead style="background: #f8fafc;">
                    <tr>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3 pl-4">Agent User ID</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Full Name</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Email</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Mobile</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Added On</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3 pr-4">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($createdAgents as $agent)
                        <tr>
                            <td class="align-middle pl-4 font-weight-bold text-dark">{{ $agent->agent_code }}</td>
                            <td class="align-middle font-weight-bold text-dark">{{ $agent->name }}</td>
                            <td class="align-middle text-muted">{{ $agent->email }}</td>
                            <td class="align-middle text-muted">{{ $agent->mobile_number ?? '—' }}</td>
                            <td class="align-middle text-muted">{{ $agent->created_at?->format('d M Y, h:i A') }}</td>
                            <td class="align-middle pr-4">
                                @if($agent->is_active)
                                    <span class="badge badge-success px-2 py-1">Active</span>
                                @else
                                    <span class="badge badge-secondary px-2 py-1">Inactive</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">No agents added yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($createdAgents->hasPages())
            <div class="card-footer bg-white border-top">
                {{ $createdAgents->links() }}
            </div>
        @endif
    </div>
</div>
@endsection
