@if(($receipt['review'] ?? false) && !isset($receipt['accepted_at']) && $application->status === \App\Enums\ApplicationStatus::DRAFT)
    <div class="alert alert-info">Specialist review requested.
        <a href="{{ route(request()->routeIs('admin.*') ? 'admin.reviews.index' : 'agent.reviews.index') }}">Review quotes</a>
    </div>
@endif
