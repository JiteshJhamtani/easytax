@extends('layouts.admin')

@section('title', 'Agent Registration Requests | EasyTax')

@section('content')
<div class="container-fluid px-4 py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4" style="gap: 1rem;">
        <div>
            <h3 class="font-weight-bold text-dark mb-1">Agent Registration Requests</h3>
            <p class="text-muted mb-0">Review self-registered agents before granting access to the Agent Portal.</p>
        </div>
        <a href="{{ route('admin.agents.index') }}" class="btn btn-outline-secondary font-weight-bold" style="border-radius: 8px;">
            <i class="fas fa-user-tie mr-1"></i> View Active Agents
        </a>
    </div>

    @if(session('success'))
        <div class="alert alert-success shadow-sm" style="border-radius: 8px;">{{ session('success') }}</div>
    @endif

    @if(session('warning'))
        <div class="alert alert-warning shadow-sm" style="border-radius: 8px;">{{ session('warning') }}</div>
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

    {{-- Approval Email Setting & SMTP Test Card --}}
    <div class="card border-0 shadow-sm mb-4" style="border-radius: 12px;">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 pb-3 border-bottom" style="gap: 1rem;">
                <div>
                    <div class="font-weight-bold text-dark mb-1">
                        <i class="fas fa-envelope-open-text text-success mr-1"></i> Admin Approval Notification Email
                    </div>
                    <div class="small text-muted">
                        Currently sending approval requests to:
                        @if(!empty($notificationRecipients))
                            <strong>{{ implode(', ', $notificationRecipients) }}</strong>
                        @else
                            <span class="text-danger">No recipient configured</span>
                        @endif
                    </div>
                </div>
                <form action="{{ route('admin.agent-requests.settings') }}" method="POST" class="form-inline" style="gap: 0.5rem;">
                    @csrf
                    <input type="email"
                           name="agent_approval_admin_email"
                           value="{{ old('agent_approval_admin_email', $configuredApprovalEmail) }}"
                           placeholder="Optional extra admin Gmail..."
                           class="form-control form-control-sm"
                           style="min-width: 240px; border-radius: 6px;">
                    <button type="submit" class="btn btn-sm btn-dark font-weight-bold" style="border-radius: 6px;">
                        Save Email
                    </button>
                </form>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center" style="gap: 1rem;">
                <div class="small text-muted">
                    <strong>SMTP Mailer:</strong> {{ config('mail.default') }}
                    ({{ config('mail.mailers.smtp.host') }}:{{ config('mail.mailers.smtp.port') }},
                    From: {{ config('mail.from.address') }})
                </div>
                <form action="{{ route('admin.agent-requests.test-email') }}" method="POST" class="form-inline" style="gap: 0.5rem;">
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
    </div>

    {{-- Status Filter Tabs --}}
    <div class="mb-3 d-flex flex-wrap" style="gap: 0.5rem;">
        <a href="{{ route('admin.agent-requests.index', ['status' => 'PENDING']) }}"
           class="btn btn-sm font-weight-bold {{ $statusFilter === 'PENDING' ? 'btn-primary' : 'btn-outline-secondary' }}"
           style="border-radius: 8px;">
            Pending ({{ $counts['pending'] }})
        </a>
        <a href="{{ route('admin.agent-requests.index', ['status' => 'APPROVED']) }}"
           class="btn btn-sm font-weight-bold {{ $statusFilter === 'APPROVED' ? 'btn-success' : 'btn-outline-secondary' }}"
           style="border-radius: 8px;">
            Approved ({{ $counts['approved'] }})
        </a>
        <a href="{{ route('admin.agent-requests.index', ['status' => 'REJECTED']) }}"
           class="btn btn-sm font-weight-bold {{ $statusFilter === 'REJECTED' ? 'btn-danger' : 'btn-outline-secondary' }}"
           style="border-radius: 8px;">
            Rejected ({{ $counts['rejected'] }})
        </a>
        <a href="{{ route('admin.agent-requests.index', ['status' => 'ALL']) }}"
           class="btn btn-sm font-weight-bold {{ $statusFilter === 'ALL' ? 'btn-dark' : 'btn-outline-secondary' }}"
           style="border-radius: 8px;">
            All
        </a>
    </div>

    {{-- Requests Table --}}
    <div class="card border-0 shadow-sm" style="border-radius: 12px; overflow: hidden;">
        <div class="table-responsive">
            <table class="responsive-card-table table table-hover mb-0">
                <thead style="background: #f8fafc;">
                    <tr>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3 pl-4">#</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Applicant</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Status</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Submitted</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3">Review Details</th>
                        <th class="border-0 text-muted text-xs font-weight-bold text-uppercase py-3 pr-4 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($requests as $req)
                        <tr>
                            <td class="align-middle pl-4 text-muted font-weight-bold">#{{ $req->id }}</td>
                            <td class="align-middle">
                                <div class="font-weight-bold text-dark">{{ $req->name }}</div>
                                <div class="small text-muted">{{ $req->email }}</div>
                                @if($req->mobile_number)
                                    <div class="small text-muted"><i class="fas fa-phone-alt mr-1"></i>{{ $req->mobile_number }}</div>
                                @endif
                            </td>
                            <td class="align-middle">
                                @if($req->isPending())
                                    <span class="badge badge-warning px-2 py-1">Pending</span>
                                @elseif($req->isApproved())
                                    <span class="badge badge-success px-2 py-1">Approved</span>
                                @else
                                    <span class="badge badge-danger px-2 py-1">Rejected</span>
                                @endif
                            </td>
                            <td class="align-middle text-sm text-muted">
                                {{ $req->created_at?->format('d M Y, h:i A') }}
                            </td>
                            <td class="align-middle text-sm">
                                @if($req->isApproved())
                                    <div>
                                        <span class="badge badge-light border">{{ $req->approvedUser?->agent_code ?? 'Agent Created' }}</span>
                                    </div>
                                    <div class="small text-muted">
                                        By {{ $req->reviewer?->name ?? 'Admin' }} on {{ $req->reviewed_at?->format('d M Y') }}
                                    </div>
                                @elseif($req->isRejected())
                                    <div class="small text-muted">
                                        By {{ $req->reviewer?->name ?? 'Admin' }} on {{ $req->reviewed_at?->format('d M Y') }}
                                    </div>
                                    @if($req->rejection_reason)
                                        <div class="small text-danger">{{ $req->rejection_reason }}</div>
                                    @endif
                                @else
                                    <span class="text-muted small">Awaiting Admin action</span>
                                @endif
                            </td>
                            <td class="align-middle text-right pr-4">
                                @if($req->isPending())
                                    <form action="{{ route('admin.agent-requests.approve', $req) }}"
                                          method="POST"
                                          class="d-inline no-loader"
                                          data-confirm-message="{{ "Approve {$req->name} ({$req->email}) and send their activation email?" }}"
                                          onsubmit="event.preventDefault(); window.dispatchEvent(new CustomEvent('confirm-action', { detail: { form: this, title: 'Approve Agent?', message: this.dataset.confirmMessage, confirmText: 'Approve', confirmColor: 'bg-emerald-600 hover:bg-emerald-700 focus:ring-emerald-500' } }));">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-success font-weight-bold mr-1" style="border-radius: 6px;">
                                            <i class="fas fa-check mr-1"></i> Approve
                                        </button>
                                    </form>
                                    <button type="button"
                                            class="btn btn-sm btn-outline-danger font-weight-bold"
                                            style="border-radius: 6px;"
                                            data-toggle="modal"
                                            data-target="#rejectModal"
                                            data-action="{{ route('admin.agent-requests.reject', $req) }}"
                                            data-applicant="{{ $req->name }} ({{ $req->email }})">
                                        <i class="fas fa-times mr-1"></i> Reject
                                    </button>
                                @elseif($req->approvedUser)
                                    <a href="{{ route('admin.agents.show', $req->approvedUser) }}" class="btn btn-sm btn-outline-primary font-weight-bold" style="border-radius: 6px;">
                                        View Agent
                                    </a>
                                @else
                                    <span class="text-muted small">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center py-5 text-muted">
                                No {{ $statusFilter === 'ALL' ? '' : strtolower($statusFilter).' ' }}agent registration requests found.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($requests->hasPages())
            <div class="card-footer bg-white border-top">
                {{ $requests->links() }}
            </div>
        @endif
    </div>
</div>

{{-- Reject Modal --}}
<div class="modal fade" id="rejectModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form id="rejectModalForm" method="POST" action="">
            @csrf
            <div class="modal-content" style="border-radius: 12px;">
                <div class="modal-header">
                    <h5 class="modal-title font-weight-bold">Reject Registration Request</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <p class="text-muted mb-3">Decline registration for <strong id="rejectApplicantLabel"></strong>?</p>
                    <div class="form-group mb-0">
                        <label for="rejection_reason" class="font-weight-bold small text-muted">Reason (Optional — included in email)</label>
                        <textarea name="rejection_reason" id="rejection_reason" rows="3" class="form-control" maxlength="500" placeholder="Optional reason for declining..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger font-weight-bold">Confirm Reject</button>
                </div>
            </div>
        </form>
    </div>
</div>
@endsection

@section('js')
<script>
    $('#rejectModal').on('show.bs.modal', function (event) {
        var button = $(event.relatedTarget);
        $('#rejectModalForm').attr('action', button.data('action'));
        $('#rejectApplicantLabel').text(button.data('applicant'));
        $('#rejection_reason').val('');
    });
</script>
@endsection
