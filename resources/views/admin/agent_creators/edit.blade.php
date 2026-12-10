@extends('layouts.admin')

@section('title', 'Edit Agent Creator | EasyTax')

@section('content')
<div class="container-fluid px-4 py-4">
    <div class="mb-4">
        <a href="{{ route('admin.agent-creators.index') }}" class="btn btn-sm btn-outline-secondary font-weight-bold" style="border-radius: 8px;">
            <i class="fas fa-arrow-left mr-1"></i> Back to Agent Creators
        </a>
    </div>

    @if($errors->any())
        <div class="alert alert-danger shadow-sm" style="border-radius: 8px;">
            <ul class="mb-0 pl-3">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row justify-content-center">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm" style="border-radius: 12px;">
                <div class="card-header bg-white border-bottom py-3 px-4">
                    <h5 class="mb-0 font-weight-bold text-dark">
                        <i class="fas fa-user-edit text-primary mr-2"></i> Edit Agent Creator
                    </h5>
                </div>
                <form action="{{ route('admin.agent-creators.update', $creator) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <div class="card-body p-4">
                        <div class="row">
                            <div class="col-md-6 form-group mb-3">
                                <label class="font-weight-bold small text-uppercase text-muted">Full Name <span class="text-danger">*</span></label>
                                <input type="text" name="name" class="form-control" value="{{ old('name', $creator->name) }}" required>
                            </div>
                            <div class="col-md-6 form-group mb-3">
                                <label class="font-weight-bold small text-uppercase text-muted">Email Address <span class="text-danger">*</span></label>
                                <input type="email" name="email" class="form-control" value="{{ old('email', $creator->email) }}" required>
                            </div>
                            <div class="col-md-6 form-group mb-0">
                                <label class="font-weight-bold small text-uppercase text-muted">New Password <span class="text-muted font-weight-normal">(Optional)</span></label>
                                <input type="password" name="password" class="form-control" minlength="6" placeholder="Leave blank to keep current password">
                            </div>
                        </div>
                    </div>
                    <div class="card-footer bg-light border-top d-flex justify-content-end" style="gap: 0.75rem;">
                        <a href="{{ route('admin.agent-creators.index') }}" class="btn btn-light border font-weight-bold">Cancel</a>
                        <button type="submit" class="btn btn-primary font-weight-bold">
                            <i class="fas fa-save mr-1"></i> Update Agent Creator
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
