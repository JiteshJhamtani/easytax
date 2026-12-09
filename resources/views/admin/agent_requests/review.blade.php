@extends('layouts.admin')

@section('title', 'Review Agent Registration | EasyTax')

@section('content')
<div class="container-fluid px-4 py-4">
    <div class="row justify-content-center">
        <div class="col-lg-7 col-md-9">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h3 class="font-weight-bold text-dark mb-0">Review Agent Registration</h3>
                <a href="{{ route('admin.agent-requests.index') }}" class="btn btn-sm btn-outline-secondary font-weight-bold" style="border-radius: 8px;">
                    <i class="fas fa-arrow-left mr-1"></i> All Requests
                </a>
            </div>

            <div class="card border-0 shadow-sm" style="border-radius: 14px;">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-start mb-4">
                        <div>
                            <h4 class="font-weight-bold text-dark mb-1">{{ $agentRequest->name }}</h4>
                            <div class="text-muted">{{ $agentRequest->email }}</div>
                            @if($agentRequest->mobile_number)
                                <div class="small text-muted mt-1"><i class="fas fa-phone-alt mr-1"></i>{{ $agentRequest->mobile_number }}</div>
                            @endif
                        </div>
                        @if($agentRequest->isPending())
                            <span class="badge badge-warning px-3 py-2">Pending Approval</span>
                        @elseif($agentRequest->isApproved())
                            <span class="badge badge-success px-3 py-2">Approved</span>
                        @else
                            <span class="badge badge-danger px-3 py-2">Rejected</span>
                        @endif
                    </div>

                    <div class="bg-light rounded p-3 mb-4 border">
                        <div class="row">
                            <div class="col-sm-6 mb-2 mb-sm-0">
                                <div class="small text-muted font-weight-bold text-uppercase">Submitted At</div>
                                <div class="font-weight-bold text-dark">{{ $agentRequest->created_at?->format('d M Y, h:i A') }}</div>
                            </div>
                            <div class="col-sm-6">
                                <div class="small text-muted font-weight-bold text-uppercase">Requested Role</div>
                                <div class="font-weight-bold text-dark">Agent</div>
                            </div>
                        </div>
                    </div>

                    @if($agentRequest->isPending())
                        <div class="d-flex flex-wrap align-items-center mb-4" style="gap: 0.75rem;">
                            <form action="{{ route('admin.agent-requests.approve', $agentRequest) }}" method="POST">
                                @csrf
                                <button type="submit" class="btn btn-success font-weight-bold px-4 py-2" style="border-radius: 8px;">
                                    <i class="fas fa-check-circle mr-1"></i> Approve &amp; Activate Agent
                                </button>
                            </form>
                        </div>

                        <hr class="my-4">

                        <form action="{{ route('admin.agent-requests.reject', $agentRequest) }}" method="POST">
                            @csrf
                            <div class="form-group">
                                <label for="rejection_reason" class="font-weight-bold small text-muted">Reject Request (Optional Reason)</label>
                                <textarea name="rejection_reason" id="rejection_reason" rows="2" class="form-control" maxlength="500" placeholder="Optional reason sent to applicant..."></textarea>
                            </div>
                            <button type="submit" class="btn btn-outline-danger font-weight-bold" style="border-radius: 8px;">
                                <i class="fas fa-times-circle mr-1"></i> Reject Request
                            </button>
                        </form>
                    @else
                        <div class="alert {{ $agentRequest->isApproved() ? 'alert-success' : 'alert-secondary' }} mb-0" style="border-radius: 8px;">
                            This request was <strong>{{ strtolower($agentRequest->status) }}</strong>
                            by <strong>{{ $agentRequest->reviewer?->name ?? 'Admin' }}</strong>
                            on {{ $agentRequest->reviewed_at?->format('d M Y, h:i A') }}.
                            @if($agentRequest->approvedUser)
                                <div class="mt-2">
                                    <a href="{{ route('admin.agents.show', $agentRequest->approvedUser) }}" class="btn btn-sm btn-dark font-weight-bold">
                                        Open Agent Profile ({{ $agentRequest->approvedUser->agent_code }})
                                    </a>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
