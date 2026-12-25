@extends('layouts.agent_creator')

@section('title', 'Manage Agents | EasyTax')

@section('content')
<div class="container-fluid px-0">
    <div class="mb-4">
        <h3 class="font-weight-bold text-dark mb-1">Agent Account Access</h3>
        <p class="text-muted mb-0">Create a new agent or update an existing agent's password. Agent details are kept private and are not listed on this dashboard.</p>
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

    <div class="row">
        {{-- Card 1: Create New Agent --}}
        <div class="col-lg-7 mb-4">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 14px;">
                <div class="card-header bg-white border-bottom py-3 px-4">
                    <h5 class="mb-0 font-weight-bold text-dark">
                        <i class="fas fa-user-plus text-success mr-2"></i> Create New Agent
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
                                <label class="font-weight-bold small text-uppercase text-muted">Password <span class="text-muted font-weight-normal">(Optional)</span></label>
                                <div class="input-group">
                                    <input type="password"
                                           name="password"
                                           id="create_agent_password"
                                           minlength="6"
                                           placeholder="Leave blank to auto-generate"
                                           class="form-control @error('password') is-invalid @enderror">
                                    <div class="input-group-append">
                                        <button class="btn btn-outline-secondary toggle-pw" type="button" data-target="create_agent_password">Show</button>
                                    </div>
                                </div>
                                <small class="form-text text-muted">Set manually if you want to share it on WhatsApp/call, or leave blank to auto-generate &amp; email.</small>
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

                            <div class="col-md-6 form-group mb-4">
                                <label class="font-weight-bold small text-uppercase text-muted">Address</label>
                                <input type="text"
                                       name="address"
                                       value="{{ old('address') }}"
                                       placeholder="Optional address..."
                                       class="form-control @error('address') is-invalid @enderror">
                            </div>
                        </div>

                        <div class="d-flex justify-content-end">
                            <button type="submit" class="btn btn-success font-weight-bold px-4 py-2" style="border-radius: 8px;">
                                <i class="fas fa-paper-plane mr-1"></i> Create Agent &amp; Send Credentials
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        {{-- Card 2: Update Existing Agent Password --}}
        <div class="col-lg-5 mb-4">
            <div class="card border-0 shadow-sm h-100" style="border-radius: 14px;">
                <div class="card-header bg-white border-bottom py-3 px-4">
                    <h5 class="mb-0 font-weight-bold text-dark">
                        <i class="fas fa-key text-primary mr-2"></i> Update Agent Password
                    </h5>
                </div>
                <div class="card-body p-4">
                    <p class="small text-muted mb-3">
                        Enter the agent's exact Email or Agent User ID (e.g. <code>AGT-000001</code>) and a new password. Updated credentials are also emailed to the agent.
                    </p>

                    <form method="POST" action="{{ route('agent-creator.agents.update-password') }}">
                        @csrf

                        <div class="form-group mb-3">
                            <label class="font-weight-bold small text-uppercase text-muted">Agent Email or User ID <span class="text-danger">*</span></label>
                            <input type="text"
                                   name="identifier"
                                   value="{{ old('identifier') }}"
                                   required
                                   placeholder="e.g. rahul@gmail.com or AGT-000001"
                                   class="form-control @error('identifier') is-invalid @enderror">
                        </div>

                        <div class="form-group mb-3">
                            <label class="font-weight-bold small text-uppercase text-muted">New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="password"
                                       name="new_password"
                                       id="update_agent_password"
                                       required
                                       minlength="6"
                                       placeholder="Minimum 6 characters"
                                       class="form-control @error('new_password') is-invalid @enderror">
                                <div class="input-group-append">
                                    <button class="btn btn-outline-secondary toggle-pw" type="button" data-target="update_agent_password">Show</button>
                                </div>
                            </div>
                        </div>

                        <div class="form-group mb-4">
                            <label class="font-weight-bold small text-uppercase text-muted">Confirm New Password <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="password"
                                       name="new_password_confirmation"
                                       id="update_agent_password_confirm"
                                       required
                                       minlength="6"
                                       placeholder="Re-enter new password"
                                       class="form-control">
                                <div class="input-group-append">
                                    <button class="btn btn-outline-secondary toggle-pw" type="button" data-target="update_agent_password_confirm">Show</button>
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary btn-block font-weight-bold py-2" style="border-radius: 8px;">
                            <i class="fas fa-sync-alt mr-1"></i> Update Password &amp; Email Agent
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('js')
<script>
document.querySelectorAll('.toggle-pw').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var input = document.getElementById(this.getAttribute('data-target'));
        if (!input) return;
        var isHidden = input.getAttribute('type') === 'password';
        input.setAttribute('type', isHidden ? 'text' : 'password');
        this.textContent = isHidden ? 'Hide' : 'Show';
    });
});
</script>
@endsection
