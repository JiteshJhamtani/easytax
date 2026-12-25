@extends('layouts.admin')
@section('title', 'GST reminders | EasyTax')
@section('content')
<div class="container-fluid py-4">
    <div class="d-flex align-items-center justify-content-between flex-wrap mb-2">
        <h3 class="font-weight-bold mb-2"><i class="fab fa-whatsapp text-success mr-2"></i>GST reminders</h3>
        <span class="badge badge-{{ $enabled ? 'success' : 'secondary' }} p-2">{{ $enabled ? 'MSG91 enabled' : 'Sending disabled' }}</span>
    </div>
    <p class="text-muted">Customers who opt in receive one WhatsApp reminder 10 days after GST registration is completed. Unsent reminders expire after 24 hours. Times in {{ config('app.timezone') }}.</p>
    @unless($enabled)
        <div class="alert alert-info">Reminders are tracked locally. Sending requires an approved template, MSG91 credentials and the sending switch.</div>
    @endunless
    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    <div class="card shadow-sm border-0">
        <div class="card-header bg-white font-weight-bold">Registration follow-ups ({{ $reminders->total() }})</div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead class="thead-light"><tr><th>Application</th><th>Customer</th><th>Agent</th><th>Due</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>
                @forelse($reminders as $reminder)
                    @php
                        $variables = $reminder->variables();
                        $phone = $reminder->recipient();
                        $pending = in_array($reminder->status, ['scheduled', 'awaiting_consent'], true);
                        $expired = $pending && $reminder->due_at->copy()->addDay()->lte(now());
                    @endphp
                    <tr>
                        <td><a href="{{ route('admin.applications.show', $reminder->application_id) }}">#{{ $reminder->application_id }}</a></td>
                        <td>{{ $variables[0] ?? $reminder->application?->customer_name ?? 'Check application' }}<br>
                            <small>{{ $phone ? '+'.$phone : 'Missing or invalid mobile' }}</small></td>
                        <td>{{ $variables[1] ?? 'Check contacts' }}<br><small>{{ $variables[2] ?? '' }}</small></td>
                        <td>{{ $reminder->due_at->format('d M Y, H:i') }}</td>
                        <td><span class="badge badge-{{ $reminder->status === 'accepted' ? 'success' : 'secondary' }}">{{ $expired ? 'Expired' : str($reminder->status === 'awaiting_consent' ? 'no_consent' : $reminder->status)->replace('_',' ')->ucfirst() }}</span>
                            <div class="small">{{ $reminder->note ?? $reminder->request_id }}</div>
                            @if($reminder->attempted_at)<small>Attempted {{ $reminder->attempted_at->format('d M, H:i') }}</small>@endif
                        </td>
                        <td>
                            <button type="button" class="btn btn-sm btn-outline-success text-nowrap mb-2" data-toggle="modal"
                                data-target="#gst-preview-{{ $reminder->id }}" aria-label="Preview WhatsApp message for application {{ $reminder->application_id }}">
                                <i class="far fa-eye mr-1" aria-hidden="true"></i>Preview
                            </button>
                            @if($pending && !$expired)
                                <form method="POST" action="{{ route('admin.gst-reminders.stop', $reminder) }}">
                                    @csrf
                                    <button class="btn btn-sm btn-link text-danger px-0">Stop reminder</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted py-5">Completed GST registrations with customer consent will appear here.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    {{ $reminders->links('pagination::bootstrap-4') }}
</div>
@foreach($reminders as $reminder)
    @php
        $values = $reminder->variables();
        $recipient = $reminder->recipient();
    @endphp
    <div class="modal fade" id="gst-preview-{{ $reminder->id }}" tabindex="-1" role="dialog"
         aria-labelledby="gst-title-{{ $reminder->id }}" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="modal-header align-items-center">
                    <div>
                        <h5 class="modal-title font-weight-bold" id="gst-title-{{ $reminder->id }}">WhatsApp preview · #{{ $reminder->application_id }}</h5>
                        <small class="text-muted">To {{ $recipient ? '+'.$recipient : 'unknown recipient' }}</small>
                    </div>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button>
                </div>
                <div class="modal-body bg-light">
                    @if($values && $recipient)
                        <div class="bg-white rounded shadow-sm p-3 text-break">
                            <strong class="d-block mb-3">GST Return Filing Reminder</strong>
                            <p>Dear {{ $values[0] }},</p>
                            <p>Congratulations on your successful GST registration through <strong>EasyTax</strong>!</p>
                            <p>As a registered taxpayer, please remember to file your applicable GST returns within the prescribed deadlines. A Nil Return may also be required even if you have no business transactions.</p>
                            <strong>Delayed or missed filing may result in:</strong>
                            <ul class="pl-3 mt-2">
                                <li>Late fees and applicable interest</li>
                                <li>GST department notices</li>
                                <li>Possible cancellation of GST registration due to prolonged non-filing</li>
                            </ul>
                            <p>For timely GST return filing assistance, please contact EasyTax or your authorized agent.</p>
                            <p><strong>Your Agent:</strong> {{ $values[1] }}<br><strong>Contact Number:</strong> {{ $values[2] }}</p>
                            <p>Regards,<br><strong>Team EasyTax</strong></p>
                            <small class="text-muted">EasyTax Global IT Solutions Pvt. Ltd.</small>
                            @foreach(['Call EasyTax', 'I Need Assistance', 'Stop Promotions'] as $label)
                                <div class="text-center text-primary border-top mt-2 pt-2">{{ $label }}</div>
                            @endforeach
                        </div>
                    @else
                        <p class="mb-0">Preview unavailable. Check the customer name, mobile number and agent or EasyTax contact details.</p>
                    @endif
                </div>
                <div class="modal-footer justify-content-between flex-nowrap">
                    <small class="text-muted">Draft using current details. MSG91 controls the final wording and buttons.</small>
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>
@endforeach
@endsection
