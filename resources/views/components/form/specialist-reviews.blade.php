@extends($admin ? 'layouts.admin' : 'layouts.agent')
@section('title', 'Specialist quotes')
@section('content')
<div class="container py-4">
    <h1 class="h3">Specialist quotes</h1>
    <p>Review the scope and charges before payment. Accepted quotes move to Applications.</p>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div role="alert" class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @forelse($reviews as $review)
        @php
            $case = $cases->get($review->application_id);
            $offer = $review->offer;
            $team = !$admin && $review->next_agent_id === auth()->id();
            $issuing = $admin && ($review->status === 'requested' || $review->expired);
            $accepting = !$admin && $review->status === 'offered' && !$review->expired;
        @endphp
        @continue(!$case)
        <section class="card p-3 mb-3" id="review-{{ $case->id }}">
            <div class="d-flex flex-wrap justify-content-between">
                <h2 class="h5">#{{ $case->id }} · {{ $case->service->name }}</h2>
                <a href="{{ route($admin ? 'admin.applications.show' : 'agent.applications.show', $case) }}">View request and documents</a>
            </div>
            <p>{{ $case->form_data['applicant_name'] ?? '' }}</p>
            @if($review->expired)
                <p class="text-danger">Quote expired. A specialist must issue a fresh quote.</p>
            @elseif($review->status === 'requested')
                <p>Awaiting specialist review</p>
            @elseif($review->status === 'team')
                <p>Awaiting parent pricing</p>
            @else
                <p>Awaiting acceptance</p>
            @endif
            @if($offer && ($admin || $team || $review->status === 'offered'))
                @include('components.form.service-receipt', ['receipt'=>$offer, 'itemized'=>$admin])
                <p>Valid until {{ \Illuminate\Support\Carbon::parse($review->expires_at)->timezone('Asia/Kolkata')->format('d M Y, h:i A') }} IST</p>
            @endif
            <form method="POST" action="{{ route($admin ? 'admin.reviews.update' : 'agent.reviews.update', $case) }}">
                @csrf
                <input type="hidden" name="revision" value="{{ $review->revision }}">
                @if($issuing || ($team && !$review->expired))
                    @if($issuing)
                        <label class="d-block">Deliverables, exclusions and expected completion
                            <textarea name="scope" class="form-control" required maxlength="1000" rows="3">{{ $offer['reason'] ?? '' }}</textarea>
                        </label>
                        <label class="d-block">Filing charge breakdown or reason no charges apply
                            <input name="charges" required maxlength="255" class="form-control" value="{{ $offer['charge_label'] ?? '' }}">
                        </label>
                    @else
                        <p>Set the professional fee and commission for your direct member. Your cost is ₹{{ number_format(($offer['fee']-$offer['commission'])/100,2) }} before filing charges.</p>
                    @endif
                    <div class="row">
                        @foreach(['fee'=>'Professional fee','commission'=>'Agent commission'] + ($issuing ? ['government'=>'Government or portal fee','portal_tax'=>'Portal GST'] : []) as $key=>$label)
                            <label class="col-md-3">{{ $label }} (₹)
                                <input name="{{ $key }}" type="number" min="{{ $key==='fee' ? 1 : 0 }}" step="0.01" required class="form-control"
                                    value="{{ $team ? number_format($offer[$key]/100,2,'.','') : '' }}">
                            </label>
                        @endforeach
                    </div>
                    @if($issuing)
                        <label class="d-block">Days valid <input type="number" min="1" max="30" name="valid_days" value="7" required></label>
                    @endif
                    <button class="btn btn-success" name="action" value="{{ $issuing ? 'offer' : 'price' }}">{{ $issuing ? 'Issue quote' : 'Confirm team price' }}</button>
                @elseif($accepting)
                    @if($offer['government'] || $offer['portal_tax'])
                        <p>By accepting, you authorise EasyTax to pay the included filing charges on the applicant’s behalf.</p>
                    @endif
                    <input type="hidden" name="payable" value="{{ $offer['payable'] }}">
                    <button class="btn btn-success" name="action" value="accept">Accept ₹{{ number_format($offer['payable']/100,2) }} and continue to payment</button>
                @endif
                <button class="btn btn-outline-danger" name="action" value="decline" formnovalidate>Decline and close</button>
            </form>
        </section>
    @empty
        <div class="card p-4">No requests awaiting a quote or acceptance.</div>
    @endforelse
    {{ $reviews->links() }}
</div>
@endsection
