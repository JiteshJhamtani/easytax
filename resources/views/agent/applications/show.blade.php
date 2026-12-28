@extends('layouts.agent')

@section('title', 'Application #' . $application->id . ' | EasyTax')

@section('content_header')
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-2 pt-2">
        <div>
            <a href="{{ route('agent.applications.index') }}"
                class="text-muted text-sm font-weight-bold mb-2 d-inline-block transition-hover">
                <i class="fas fa-arrow-left mr-1"></i> Back to Applications
            </a>

            @php
                $status = strtolower($application->status->value ?? 'unknown');

                $statusClass = match ($status) {
                    'completed' => 'badge-success-soft',
                    'pending' => 'badge-warning-soft',
                    'rejected' => 'badge-danger-soft',
                    'cancelled' => 'badge-secondary-soft',
                    default => 'badge-primary-soft',
                };
            @endphp

            <div class="d-flex align-items-center mt-1">
                <h1 class="h3 font-weight-bold mb-0 text-dark">
                    Application #{{ $application->id }}
                </h1>
                <span class="badge {{ $statusClass }} ml-3 px-3 py-2 text-uppercase"
                    style="font-size: 0.75rem; letter-spacing: 0.5px;">
                    {{ $application->status->value ?? 'UNKNOWN' }}
                </span>
            </div>

            <p class="text-muted mt-2 mb-0 text-sm">
                <i class="far fa-calendar-alt mr-1"></i>
                Submitted on <span
                    class="font-weight-bold">{{ optional($application->created_at)->format('F d, Y \a\t h:i A') }}</span>
            </p>
        </div>
    </div>
@stop

@section('content')
    @include('components.form.specialist-status')
    @include('components.form.service-receipt')
    @include('components.form.case-documents', ['scope'=>'agent'])
    <div class="row">

        {{-- LEFT COLUMN --}}
        <div class="col-lg-8">

            {{-- QUICK STATS CARDS --}}
            <div class="row mb-4">
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm h-100 summary-card">
                        <div class="card-body d-flex align-items-center">
                            <div class="icon-box bg-success-soft text-success mr-3">
                                <i class="fas fa-wallet fa-lg"></i>
                            </div>
                            <div>
                                <h6 class="text-muted text-uppercase text-xs font-weight-bold mb-1">{{ isset($receipt['total']) ? 'Total fee' : 'Total Amount' }}</h6>
                                <h4 class="mb-0 font-weight-bold text-dark">
                                    {{ ($receipt['review'] ?? false) && !isset($receipt['accepted_at']) ? 'By quote' : '₹'.number_format(isset($receipt['total']) ? $receipt['total']/100 : $application->getEffectiveAmount(), 2) }}</h4>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm h-100 summary-card">
                        <div class="card-body d-flex align-items-center">
                            <div class="icon-box bg-primary-soft text-primary mr-3">
                                <i class="fas fa-hand-holding-usd fa-lg"></i>
                            </div>
                            <div>
                                <h6 class="text-muted text-uppercase text-xs font-weight-bold mb-1">Commission</h6>
                                <h4 class="mb-0 font-weight-bold text-dark">
                                    {{ ($receipt['review'] ?? false) && !isset($receipt['accepted_at']) ? 'By quote' : '₹'.number_format(isset($receipt['commission']) ? $receipt['commission']/100 : $application->getEffectiveCommission(), 2) }}</h4>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    @php $paymentStatus = strtolower($application->payment_status->value ?? 'pending'); @endphp
                    <div class="card border-0 shadow-sm h-100 summary-card">
                        <div class="card-body d-flex align-items-center">
                            <div
                                class="icon-box {{ $paymentStatus === 'paid' || $paymentStatus === 'success' ? 'bg-success-soft text-success' : 'bg-warning-soft text-warning' }} mr-3">
                                <i
                                    class="fas {{ $paymentStatus === 'paid' || $paymentStatus === 'success' ? 'fa-check-double' : 'fa-hourglass-half' }} fa-lg"></i>
                            </div>
                            <div>
                                <h6 class="text-muted text-uppercase text-xs font-weight-bold mb-1">Payment Status</h6>
                                <h4 class="mb-0 font-weight-bold text-dark text-capitalize">{{ $paymentStatus }}</h4>
                            </div>
                        </div>
                    </div>  
                </div>
            </div>

            {{-- SPECIAL INSTRUCTIONS / MESSAGE CARD --}}
            @php
                $agentNote = $application->agent_notes ?: (is_array($application->form_data) ? ($application->form_data['agent_notes'] ?? null) : null);
            @endphp
            <div class="card border-0 shadow-sm mb-4 rounded-lg" style="background: #fffbeb; border-left: 5px solid #f59e0b !important;">
                <div class="card-body p-3">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <div class="d-flex align-items-center" style="gap: 0.5rem;">
                            <i class="fas fa-comment-dots text-warning fa-lg"></i>
                            <h6 class="font-weight-bold text-dark m-0" style="font-size: 0.95rem;">
                                Special Instructions / Message for Operator
                            </h6>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-warning font-weight-bold" style="border-radius: 6px; font-size: 0.75rem;" data-toggle="collapse" data-target="#editNoteForm">
                            <i class="fas fa-edit mr-1"></i> {{ $agentNote ? 'Edit Message' : 'Add Message' }}
                        </button>
                    </div>
                    @if($agentNote)
                        <p class="m-0 text-dark font-weight-500" style="font-size: 0.9rem; white-space: pre-line; line-height: 1.5;">{{ $agentNote }}</p>
                    @else
                        <p class="m-0 text-muted italic" style="font-size: 0.85rem;">No special message or instructions attached to this application yet.</p>
                    @endif

                    <div class="collapse mt-3 pt-3 border-top" id="editNoteForm">
                        <form method="POST" action="{{ route('agent.applications.update-notes', $application) }}">
                            @csrf
                            @method('PATCH')
                            <div class="form-group mb-2">
                                <label class="text-xs font-weight-bold text-uppercase text-muted">Message to Operator / Admin</label>
                                <textarea name="agent_notes" class="form-control" rows="3" placeholder="Enter instructions or remarks..." style="border-radius: 8px; font-size: 0.9rem;">{{ $agentNote }}</textarea>
                            </div>
                            <div class="d-flex justify-content-end" style="gap: 0.5rem;">
                                <button type="button" class="btn btn-sm btn-secondary" data-toggle="collapse" data-target="#editNoteForm" style="border-radius: 6px;">Cancel</button>
                                <button type="submit" class="btn btn-sm btn-warning font-weight-bold" style="border-radius: 6px;"><i class="fas fa-save mr-1"></i> Save Message</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            {{-- MAIN DETAILS CARD --}}
            <div class="card border-0 shadow-sm mb-4 rounded-lg">
                <div class="card-header bg-white py-3 border-bottom-0 d-flex justify-content-between align-items-center">
                    <h3 class="card-title font-weight-bold text-dark mb-0">
                        <i class="fas fa-file-invoice text-primary mr-2"></i>
                        Core Details
                    </h3>

                    {{-- THE BUTTONS --}}
                    <div class="d-flex gap-2">
                        
                       @php 
                      
                            $currentStatus = $application->status instanceof \App\Enums\ApplicationStatus 
                                ? $application->status->value 
                                : (is_string($application->status) ? $application->status : '');
                                
                            $paymentStr = $application->payment_status instanceof \App\Enums\PaymentStatus
                                ? $application->payment_status->value
                                : (is_string($application->payment_status) ? $application->payment_status : '');

                            $isPaid = in_array(strtoupper($paymentStr), ['SUCCESS', 'PAID']);
                            $confirmMsg = $isPaid 
                                ? 'Are you sure you want to cancel? Since payment is already completed, you must contact the Admin for a refund. Do you want to proceed?' 
                                : 'Are you sure you want to cancel this application?';
                        @endphp

                       {{-- 💳 RAZORPAY RETRY BUTTON --}}
                       @if((!($receipt['review'] ?? false) || isset($receipt['accepted_at'])) && in_array(strtoupper($paymentStr), ['FAILED', 'PENDING']) && strtoupper($currentStatus) !== 'CANCELLED')
                            <form action="{{ route('applications.retryPayment', $application) }}" method="POST" class="mr-2">
                                @csrf
                                <button type="submit" class="btn btn-sm shadow-sm font-weight-bold text-white pulse-green" style="background-color: #1E9C5D; border-color: #1E9C5D;">
                                    <i class="fas fa-credit-card mr-1"></i> Pay Now to Complete
                                </button>
                            </form>
                        @endif
                        @if (strtoupper($currentStatus) !== 'CANCELLED')
                            <form id="cancelApplicationForm" action="{{ route('agent.applications.cancel', $application) }}" method="POST" class="mr-2">
                                @csrf
                                @method('PATCH')
                                <button type="button" onclick="openCancelModal('{{ addslashes($confirmMsg) }}')" class="btn btn-sm btn-outline-danger shadow-sm font-weight-bold">
                                    <i class="fas fa-times-circle mr-1"></i> Cancel Application
                                </button>
                            </form>
                        @else
                            <button type="button" class="btn btn-sm btn-light text-muted border shadow-sm font-weight-bold" disabled>
                                <i class="fas fa-ban mr-1"></i> Cancelled
                            </button>
                        @endif

                        <button onclick="window.print()" class="btn btn-sm btn-primary shadow-sm font-weight-bold mr-2">
                            <i class="fas fa-print mr-1"></i> Print Summary
                        </button>
                        <a href="{{ route('agent.applications.exportSingle', $application) }}" class="btn btn-sm btn-outline-success shadow-sm font-weight-bold">
                            <i class="fas fa-file-excel mr-1"></i> Export Data
                        </a>
                    </div>
                </div>

                <div class="card-body p-0">
                    <table class="responsive-card-table table table-hover mb-0 detail-table">
                        <tbody>
                            <tr>
                                <td class="text-muted text-uppercase text-xs font-weight-bold w-30 align-middle pl-4 border-top-0">
                                    Service Required</td>
                                <td class="font-weight-bold text-dark border-top-0">
                                    {{ $application->service->name ?? 'N/A' }}</td>
                            </tr>
                            <tr>
                                <td class="text-muted text-uppercase text-xs font-weight-bold w-30 align-middle pl-4">
                                    Payment Reference</td>
                                <td><code class="px-2 py-1 bg-light text-dark rounded border font-weight-bold">{{ $application->payment_reference ?? 'N/A' }}</code>
                                </td>
                            </tr>
                            <tr>
                                <td class="text-muted text-uppercase text-xs font-weight-bold w-30 align-middle pl-4">
                                    Application ID</td>
                                <td><span class="text-muted font-weight-bold">#{{ $application->id }}</span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

           {{-- ============================================================== --}}
            {{-- CLIENT INFORMATION CARD (AGENT DISPLAY)                        --}}
            {{-- ============================================================== --}}
            <div class="card border-0 shadow-sm mb-4 rounded-lg">
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h3 class="card-title font-weight-bold text-dark mb-0">
                        <i class="fas fa-user-circle text-primary mr-2"></i> Client Information
                    </h3>
                </div>
                
                @php 
                    // 1. Decode JSON Safely
                    $rawFormData = is_string($application->form_data) ? json_decode($application->form_data, true) : ($application->form_data ?? []);
                    
                    // 2. Hide backend credentials & internal tracker state from the loop (MOA/AOA hidden here!)
                    $formData = array_filter($rawFormData, fn($key) => !str_starts_with($key, '_') && !preg_match('/password|credential|secret|otp|token/i', $key) && !in_array($key, ['admin_username', 'admin_password', 'moa', 'aoa', 'gst_monthly_filings']), ARRAY_FILTER_USE_KEY);

                    // 3. SMART REPEATER ENGINE
                    if (isset($formData['filing_summary'])) {
                        $formData = ['filing_summary' => $formData['filing_summary']] + $formData;
                        unset($formData['type_user']);
                    }
                    if (isset($formData['monthly_bill_count'])) {
                        unset($formData['turnover']);
                    }
                    $regularData = [];
                    $repeaterGroups = [];
                    
                    foreach($formData as $key => $value) {
                        if (empty($value) && $value !== '0' && $value !== 0) {
                            continue;
                        }

                        if (str_starts_with($key, 'director_') || str_starts_with($key, 'member_') || str_starts_with($key, 'partner_')) {
                            if (preg_match('/^([a-zA-Z]+)_(\d+)_(.+)$/', $key, $matches)) {
                                $prefix = $matches[1]; 
                                $index = (int)$matches[2] - 1; 
                                $subField = $matches[3]; 
                                $repeaterGroups[$prefix][$index][$subField] = $value;
                            } else {
                                $regularData[$key] = $value;
                            }
                        } else {
                            $regularData[$key] = $value;
                        }
                    }

                    // 4. CLEANUP FILTER: Remove any member that is completely empty
                    foreach ($repeaterGroups as $prefix => $items) {
                        foreach ($items as $index => $itemData) {
                            $hasData = false;
                            foreach ($itemData as $val) {
                                if (!empty($val) || $val === '0' || $val === 0) {
                                    $hasData = true;
                                    break;
                                }
                            }
                            if (!$hasData) {
                                unset($repeaterGroups[$prefix][$index]); 
                            }
                        }
                    }

                    // 5. Safe formatting helper to prevent any Array to string conversion or object crashes
                    $formatFieldValue = function ($val) {
                        if ($val === null || ($val === '' && $val !== '0' && $val !== 0)) {
                            return 'Not provided';
                        }
                        if (is_bool($val)) {
                            return $val ? 'Yes' : 'No';
                        }
                        if (is_array($val)) {
                            $hasNested = false;
                            foreach ($val as $item) {
                                if (is_array($item) || is_object($item)) {
                                    $hasNested = true;
                                    break;
                                }
                            }
                            if ($hasNested) {
                                return json_encode($val, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                            }
                            if (empty($val)) {
                                return 'Not provided';
                            }
                            if (!array_is_list($val)) {
                                $parts = [];
                                foreach ($val as $k => $v) {
                                    $parts[] = ucwords(str_replace('_', ' ', $k)) . ': ' . (is_bool($v) ? ($v ? 'Yes' : 'No') : (string)$v);
                                }
                                return implode(' | ', $parts);
                            }
                            return implode(', ', array_map(fn($v) => is_bool($v) ? ($v ? 'Yes' : 'No') : (string)$v, $val));
                        }
                        if (is_object($val)) {
                            return json_encode($val, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        }
                        return (string) $val;
                    };
                @endphp

                <div class="card-body p-4 bg-light rounded-bottom">
                    
                    {{-- REGULAR FORM FIELDS (Top Section) --}}
                    @if(count($regularData) > 0)
                        <div class="row">
                            @foreach($regularData as $key => $value)
                                <div class="col-md-6 mb-3">
                                    <div class="bg-white p-3 rounded-lg border shadow-sm h-100 data-box transition-hover" style="border-left: 3px solid #1e9c5d !important;">
                                        <span class="d-block text-muted text-uppercase text-xs font-weight-bold mb-1">{{ str_replace('_', ' ', $key) }}</span>
                                        <span class="text-dark font-weight-normal" style="word-break: break-word;">
                                            {{ $formatFieldValue($value) }}
                                        </span>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @elseif(empty($repeaterGroups))
                        <div class="text-center text-muted py-4">
                            <div class="bg-white rounded-circle d-inline-flex align-items-center justify-content-center mb-3 shadow-sm border" style="width: 70px; height: 70px;">
                                <i class="fas fa-inbox fa-2x text-secondary opacity-50"></i>
                            </div>
                            <h6 class="font-weight-bold">No Client Data</h6>
                            <p class="text-sm mb-0">No form data was captured for this application.</p>
                        </div>
                    @endif

                    {{-- DYNAMIC REPEATER BOXES (Member/Director Details) --}}
                    @foreach($repeaterGroups as $groupName => $items)
                        @if(count($items) > 0)
                            <h5 class="font-weight-bold text-dark mt-4 mb-3 border-bottom pb-2">
                                <i class="fas fa-users text-primary mr-2"></i> {{ ucfirst($groupName) }} Details
                            </h5>
                            
                            @foreach($items as $index => $itemData)
                                <div class="row mb-2">
                                    <div class="col-12">
                                        <strong class="text-muted text-xs text-uppercase mb-2 d-block">{{ ucfirst($groupName) }} {{ $index + 1 }}</strong>
                                    </div>
                                    @foreach($itemData as $subKey => $subValue)
                                        <div class="col-md-4 mb-3">
                                            <div class="bg-white p-3 rounded-lg border shadow-sm h-100 data-box transition-hover" style="border-left: 3px solid #1e9c5d !important;">
                                                <span class="d-block text-muted text-xs font-weight-bold text-uppercase mb-1">{{ str_replace('_', ' ', $subKey) }}</span>
                                                <span class="text-dark font-weight-normal" style="word-break: break-word;">
                                                    {{ $formatFieldValue($subValue) }}
                                                </span>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        @endif
                    @endforeach

                </div>
            </div>

         
        {{-- ============================================================== --}}
            {{-- DELIVERABLES & CREDENTIALS CARD (AGENT DISPLAY)                --}}
            {{-- ============================================================== --}}
            @php
                $companyServices = [
                    'fpo-registration', 
                    'section-8-company', 
                    'llp-registation', 
                    'opc-registation', 
                    'private-limited-company-registration'
                ];
                
                $isCompanySetup = in_array($application->service->slug ?? '', $companyServices);
                $isGstSetup = in_array($application->service->slug ?? '', ['gst-registration', 'gst-return-filing', 'gst-annual-package']);
            @endphp

            {{-- SCENARIO 1: COMPANY REGISTRATIONS (MOA / AOA / INCORPORATION) --}}
            @if($isCompanySetup && (!empty($application->form_data['moa']) || !empty($application->form_data['aoa']) || $application->getMedia('final_deliverables')->count()))
            <div class="card border-0 shadow-sm mb-4 rounded-lg">
                <div class="card-header bg-white py-3 border-bottom">
                    <h3 class="card-title font-weight-bold text-dark mb-0">
                        <i class="fas fa-file-signature text-primary mr-2"></i> Corporate Documents & Deliverables
                    </h3>
                </div>
                <div class="card-body p-4 bg-primary-soft rounded-bottom">
                    <div class="row">
                        @if(!empty($application->form_data['moa']))
                        <div class="col-md-6 mb-3">
                            <div class="bg-white p-3 rounded-lg border shadow-sm h-100 data-box transition-hover" style="border-left: 3px solid #1a73e8;">
                                <span class="d-block text-muted text-uppercase text-xs font-weight-bold mb-1">MOA Details</span>
                                <span class="text-dark font-weight-normal" style="font-size: 1.05rem; word-wrap: break-word;">{{ $application->form_data['moa'] }}</span>
                            </div>
                        </div>
                        @endif
                        
                        @if(!empty($application->form_data['aoa']))
                        <div class="col-md-6 mb-3">
                            <div class="bg-white p-3 rounded-lg border shadow-sm h-100 data-box transition-hover" style="border-left: 3px solid #1a73e8;">
                                <span class="d-block text-muted text-uppercase text-xs font-weight-bold mb-1">AOA Details</span>
                                <span class="text-dark font-weight-normal" style="font-size: 1.05rem; word-wrap: break-word;">{{ $application->form_data['aoa'] }}</span>
                            </div>
                        </div>
                        @endif
                    </div>

                    @if ($application->getMedia('final_deliverables')->count())
                        <h6 class="font-weight-bold text-dark mt-3 mb-3">Incorporation Certificate</h6>
                        <div class="document-list">
                            @foreach ($application->getMedia('final_deliverables') as $doc)
                                <div class="document-item d-flex align-items-center p-3 mb-2 bg-white rounded-lg border shadow-sm">
                                    <div class="document-icon bg-light rounded d-flex align-items-center justify-content-center mr-3" style="width: 40px; height: 40px;">
                                        <i class="fas fa-file-pdf text-danger fa-lg"></i>
                                    </div>
                                    <div class="document-info flex-grow-1">
                                        <div class="text-dark font-weight-bold text-sm">{{ $doc->name }}</div>
                                    </div>
                                    <div class="d-flex gap-2">
                                        <a href="{{ route('agent.documents.view', $doc->id) }}" target="_blank" class="btn btn-sm btn-light border text-primary"><i class="fas fa-eye"></i> View</a>
                                        <a href="{{ route('agent.documents.download', $doc->id) }}" class="btn btn-sm btn-primary"><i class="fas fa-download"></i> Download</a>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            
            {{-- SCENARIO 2: GST REGISTRATION (USERNAME / PASSWORD) --}}
            @elseif($isGstSetup && (!empty($application->form_data['admin_username']) || !empty($application->form_data['admin_password']) || $application->getMedia('final_deliverables')->count()))
            <div class="card border-0 shadow-sm mb-4 rounded-lg">
                <div class="card-header bg-white py-3 border-bottom">
                    <h3 class="card-title font-weight-bold text-dark mb-0">
                        <i class="fas fa-key text-primary mr-2"></i> GST Credentials & Deliverables
                    </h3>
                </div>
                <div class="card-body p-4 bg-primary-soft rounded-bottom">
                    <div class="row">
                        @if(!empty($application->form_data['admin_username']))
                        <div class="col-md-6 mb-3">
                            <div class="bg-white p-3 rounded-lg border shadow-sm h-100 data-box transition-hover" style="border-left: 3px solid #1a73e8;">
                                <span class="d-block text-muted text-uppercase text-xs font-weight-bold mb-1">GST Username</span>
                                <span class="text-dark font-weight-bold" style="font-size: 1.1rem; letter-spacing: 1px;">{{ $application->form_data['admin_username'] }}</span>
                            </div>
                        </div>
                        @endif
                        
                        @if(!empty($application->form_data['admin_password']))
                        <div class="col-md-6 mb-3">
                            <div class="bg-white p-3 rounded-lg border shadow-sm h-100 data-box transition-hover" style="border-left: 3px solid #1a73e8;">
                                <span class="d-block text-muted text-uppercase text-xs font-weight-bold mb-1">GST Password</span>
                                @php
                                    try {
                                        $gstPassword = \Illuminate\Support\Facades\Crypt::decryptString($application->form_data['admin_password']);
                                    } catch (\Exception $e) {
                                        $gstPassword = $application->form_data['admin_password'];
                                    }
                                @endphp
                                <span class="text-dark font-weight-bold" style="font-size: 1.1rem;">{{ $gstPassword }}</span>
                            </div>
                        </div>
                        @endif
                    </div>

                    @if ($application->getMedia('final_deliverables')->count())
                        <h6 class="font-weight-bold text-dark mt-3 mb-3">GST Certificate</h6>
                        <div class="document-list">
                            @foreach ($application->getMedia('final_deliverables') as $doc)
                                <div class="document-item d-flex align-items-center p-3 mb-2 bg-white rounded-lg border shadow-sm">
                                    <div class="document-icon bg-light rounded d-flex align-items-center justify-content-center mr-3" style="width: 40px; height: 40px;">
                                        <i class="fas fa-file-pdf text-danger fa-lg"></i>
                                    </div>
                                    <div class="document-info flex-grow-1">
                                        <div class="text-dark font-weight-bold text-sm">{{ $doc->name }}</div>
                                    </div>
                                    <div class="d-flex gap-2">
                                        <a href="{{ route('agent.documents.view', $doc->id) }}" target="_blank" class="btn btn-sm btn-light border text-primary"><i class="fas fa-eye"></i> View</a>
                                        <a href="{{ route('agent.documents.download', $doc->id) }}" class="btn btn-sm btn-primary"><i class="fas fa-download"></i> Download</a>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            @endif

            {{-- 12-MONTH GST COMPLIANCE TRACKER (GST ANNUAL PACKAGE ONLY) --}}
            @if($application->isGstAnnualPackage())
            <div class="card border-0 shadow-sm mb-4 rounded-lg">
                <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center">
                    <div>
                        <h3 class="card-title font-weight-bold text-dark mb-0">
                            <i class="fas fa-calendar-check text-success mr-2"></i> 12-Month GST Filing Compliance Tracker
                        </h3>
                        <p class="text-muted small mb-0 mt-1">
                            Return filings (GSTR-1 & GSTR-3B) for this annual package.
                        </p>
                    </div>
                    <div class="mt-2 mt-md-0 d-flex align-items-center gap-2">
                        <span class="badge badge-success px-3 py-2 font-weight-bold" style="font-size: 0.85rem;">
                            {{ $application->gst_annual_completed_months_count }} / {{ count($application->gst_monthly_filings) }} Filings Done
                        </span>
                        @if($application->isGstAnnualExpired())
                            <a href="{{ route('agent.applications.renew-gst-annual', $application->id) }}" class="btn btn-sm btn-danger font-weight-bold shadow-sm">
                                <i class="fas fa-sync-alt mr-1"></i> Renew Annual Package
                            </a>
                        @elseif($application->isGstAnnualExpiringSoon())
                            <a href="{{ route('agent.applications.renew-gst-annual', $application->id) }}" class="btn btn-sm btn-warning font-weight-bold shadow-sm text-dark">
                                <i class="fas fa-clock mr-1"></i> Renew Soon (Exp: {{ $application->gst_annual_expiry_date?->format('d M Y') }})
                            </a>
                        @endif
                    </div>
                </div>

                <div class="card-body p-4">
                    {{-- Expiry Alert Callout --}}
                    @if($application->isGstAnnualExpired())
                        <div class="alert alert-danger rounded-lg border-0 shadow-sm d-flex justify-content-between align-items-center mb-4">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-exclamation-triangle fa-2x mr-3 text-danger"></i>
                                <div>
                                    <h6 class="font-weight-bold mb-1">Annual Subscription Expired!</h6>
                                    <p class="mb-0 text-sm">
                                        The 1-year service duration for this GST Annual Package expired on <strong>{{ $application->gst_annual_expiry_date?->format('d M Y') }}</strong>.
                                    </p>
                                </div>
                            </div>
                            <a href="{{ route('agent.applications.renew-gst-annual', $application->id) }}" class="btn btn-danger font-weight-bold">
                                Renew Now
                            </a>
                        </div>
                    @endif

                    {{-- Progress Bar --}}
                    @php
                        $progressPercent = min(100, round(($application->gst_annual_completed_months_count / count($application->gst_monthly_filings)) * 100));
                    @endphp
                    <div class="mb-4">
                        <div class="d-flex justify-content-between text-xs font-weight-bold text-muted text-uppercase mb-1">
                            <span>Annual Filing Progress</span>
                            <span>{{ $progressPercent }}% Completed</span>
                        </div>
                        <div class="progress" style="height: 10px; border-radius: 6px;">
                            <div class="progress-bar bg-success" role="progressbar" style="width: {{ $progressPercent }}%;" aria-valuenow="{{ $progressPercent }}" aria-valuemin="0" aria-valuemax="100"></div>
                        </div>
                    </div>

                    {{-- Months Table --}}
                    <div class="table-responsive">
                        <table class="table table-hover table-bordered mb-0">
                            <thead class="bg-light text-muted text-uppercase text-xs">
                                <tr>
                                    <th style="width: 50px;">#</th>
                                    <th>Filing Period</th>
                                    <th>Status</th>
                                    <th>Filing Date</th>
                                    <th>ARN / Ack No.</th>
                                    <th class="text-center" style="width: 120px;">Receipt</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($application->gst_monthly_filings as $index => $filing)
                                    <tr>
                                        <td class="font-weight-bold text-muted">{{ $index + 1 }}</td>
                                        <td class="font-weight-bold text-dark">{{ $filing['month_label'] }}</td>
                                        <td>
                                            @if($filing['status'] === 'FILED')
                                                <span class="badge badge-success px-2 py-1"><i class="fas fa-check mr-1"></i> Done</span>
                                            @elseif($filing['status'] === 'IN_PROGRESS')
                                                <span class="badge badge-info px-2 py-1"><i class="fas fa-spinner fa-spin mr-1"></i> In Progress</span>
                                            @elseif($filing['status'] === 'NOT_APPLICABLE')
                                                <span class="badge badge-secondary px-2 py-1">N/A</span>
                                            @else
                                                <span class="badge badge-warning text-dark px-2 py-1"><i class="far fa-clock mr-1"></i> Pending</span>
                                            @endif
                                        </td>
                                        <td>
                                            @php
                                                $displayFiledDate = '-';
                                                if (!empty($filing['filed_at'])) {
                                                    try {
                                                        $displayFiledDate = \Carbon\Carbon::parse($filing['filed_at'])->format('d M Y');
                                                    } catch (\Exception $e) {
                                                        $displayFiledDate = $filing['filed_at'];
                                                    }
                                                }
                                            @endphp
                                            {{ $displayFiledDate }}
                                        </td>
                                        <td>
                                            <span class="font-weight-bold font-monospace text-dark">{{ $filing['arn'] ?? '-' }}</span>
                                        </td>
                                        <td class="text-center">
                                            @if(!empty($filing['media_id']))
                                                <a href="{{ route('agent.documents.download', $filing['media_id']) }}" class="btn btn-xs btn-outline-success font-weight-bold" target="_blank">
                                                    <i class="fas fa-download mr-1"></i> Receipt
                                                </a>
                                            @else
                                                <span class="text-muted text-xs">-</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            @endif
            </div>


        {{-- RIGHT COLUMN --}}
        <div class="col-lg-4">
            {{-- DOCUMENTS --}}
            <div class="card border-0 shadow-sm rounded-lg">
                <div class="card-header bg-white py-3 border-bottom text-center">
                    <h3 class="card-title font-weight-bold text-dark w-100 float-none mb-0">
                        <i class="fas fa-paperclip text-orange mr-2"></i>
                        Attached Documents
                    </h3>
                </div>

                <div class="card-body p-4">
                    @php
                        // Filter out 'final_deliverables' so GST Certificates don't show up twice
                        $generalDocs = $application->media->where('collection_name', '!==', 'final_deliverables');
                    @endphp

                    @if ($generalDocs->count() > 0)
                        <div class="document-list">
                            @foreach ($generalDocs as $doc)
                                <div class="document-item d-flex align-items-center p-3 mb-3 bg-white rounded-lg border shadow-sm transition-hover">

                                    <div class="document-icon bg-light rounded d-flex align-items-center justify-content-center mr-3"
                                        style="width: 45px; height: 45px; flex-shrink: 0;">
                                        @php
                                            $ext = strtolower(pathinfo($doc->file_name ?? '', PATHINFO_EXTENSION));
                                            $icon = match ($ext) {
                                                'pdf' => 'fa-file-pdf text-danger',
                                                'jpg', 'jpeg', 'png' => 'fa-file-image text-primary',
                                                'doc', 'docx' => 'fa-file-word text-info',
                                                default => 'fa-file-alt text-secondary',
                                            };
                                        @endphp
                                        <i class="fas {{ $icon }} fa-lg"></i>
                                    </div>

                                    <div class="document-info flex-grow-1 overflow-hidden pr-2">
                                        <div class="text-dark font-weight-bold text-truncate text-sm mb-1" title="{{ $doc->name }}">
                                            {{ $doc->custom_properties['label'] ?? $doc->name }}
                                        </div>
                                        <div class="text-muted text-xs text-uppercase font-weight-bold">
                                            {{ strtoupper($ext) ?: 'FILE' }} • {{ number_format($doc->size / 1024, 1) }} KB
                                            
                                            {{-- Show which bucket it came from (e.g., partner_pan_1) --}}
                                            @if($doc->collection_name !== 'documents' && $doc->collection_name !== 'default')
                                                 • <span class="text-primary">{{ ucwords(str_replace('_', ' ', $doc->collection_name)) }}</span>
                                            @endif
                                        </div>
                                    </div>

                                    {{-- SECURE VIEW AND DOWNLOAD BUTTONS --}}
                                    <div class="d-flex flex-column flex-sm-row gap-2">
                                        <a href="{{ route('agent.documents.view', $doc->id) }}" target="_blank"
                                            class="btn btn-sm btn-light border text-primary shadow-sm px-2" title="View Document">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                        <a href="{{ route('agent.documents.download', $doc->id) }}"
                                            class="btn btn-sm btn-primary shadow-sm px-2" title="Download Document">
                                            <i class="fas fa-download"></i>
                                        </a>
                                    </div>

                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="text-center py-4 text-muted">
                            <div class="bg-light rounded-circle d-inline-flex align-items-center justify-content-center mb-3"
                                style="width: 60px; height: 60px;">
                                <i class="fas fa-folder-open fa-2x text-secondary"></i>
                            </div>
                            <h6 class="font-weight-bold">No Documents</h6>
                            <p class="text-sm mb-0">No files have been attached.</p>
                        </div>
                    @endif
                </div>
            </div>
            
            {{-- NOTICE --}}
            <div class="card border-0 bg-primary-soft mt-4 rounded-lg">
                <div class="card-body">
                    <h5 class="font-weight-bold text-primary mb-2 text-sm text-uppercase">
                        <i class="fas fa-info-circle mr-1"></i> Agent Note
                    </h5>
                    <p class="text-primary-dark mb-0 text-sm">
                        Please verify all uploaded documents and submitted data carefully before marking this application as
                        completed.
                    </p>
                </div>
            </div>

        </div>

    </div>

    {{-- CUSTOM CANCELLATION MODAL --}}
    <div id="customCancelModal" class="custom-modal-backdrop" style="display: none;">
        <div class="custom-modal-dialog shadow-lg">
            <div class="custom-modal-content">
                <div class="custom-modal-header bg-danger-soft">
                    <h5 class="mb-0 text-danger font-weight-bold">
                        <i class="fas fa-exclamation-triangle mr-2"></i> Confirm Cancellation
                    </h5>
                </div>
                <div class="custom-modal-body p-4 text-center">
                    <div class="mb-3">
                        <i class="fas fa-times-circle text-danger" style="font-size: 3rem; opacity: 0.8;"></i>
                    </div>
                    <p id="cancelModalMessage" class="mb-0 font-weight-bold text-dark" style="font-size: 1.1rem;"></p>
                    <p class="text-muted text-sm mt-2">This action cannot be undone.</p>
                </div>
                <div class="custom-modal-footer">
                    <button type="button" class="btn btn-light border font-weight-bold" onclick="closeCancelModal()">No, Go Back</button>
                    <button type="button" class="btn btn-danger font-weight-bold shadow-sm" onclick="submitCancelForm()">Yes, Cancel It</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('css')
    <style>
        :root {
            --brand-green: #1E9C5D;
            --brand-green-soft: #EDF7F4;
            --brand-slate: #2E3D4E;
            --brand-slate-soft: #f8f9fa;
        }

        /* ── TYPOGRAPHY & UTILITIES ── */
        .w-30 { width: 30%; }
        .text-xs { font-size: 0.75rem; }
        
        .text-primary { color: var(--brand-green) !important; }
        .text-primary-dark { color: #157a48 !important; } 

        /* ── PREMIUM SOFT BACKGROUNDS ── */
        .bg-primary-soft { background-color: var(--brand-green-soft) !important; }
        .bg-success-soft { background-color: var(--brand-green-soft) !important; } 
        .bg-warning-soft { background-color: #FEF3C7 !important; }
        .bg-danger-soft  { background-color: #FEE2E2 !important; }
        .bg-secondary-soft { background-color: #f1f3f4 !important; }

        /* ── PREMIUM STATUS BADGES ── */
        .badge {
            font-size: 0.75rem;
            font-weight: 700;
            padding: 0.4rem 0.85rem !important;
            border-radius: 6px;
            border: none !important;
        }
        .badge-primary-soft, .badge-success-soft { 
            background-color: var(--brand-green-soft); 
            color: var(--brand-green); 
        }
        .badge-warning-soft { background-color: #FEF3C7; color: #D97706; }
        .badge-danger-soft  { background-color: #FEE2E2; color: #DC2626; }
        .badge-secondary-soft { background-color: #f1f3f4; color: #5f6368; }

        /* ── PREMIUM CARDS & ICONS ── */
        .card {
            border-radius: 16px !important;
            box-shadow: 0 4px 12px rgba(0,0,0,0.02) !important;
            border: 1px solid #e8ecf0 !important;
        }
        .card-header {
            border-bottom: 1px solid #e8ecf0 !important;
            border-radius: 16px 16px 0 0 !important;
        }
        .icon-box {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        /* ── DETAIL TABLES ── */
        .detail-table td {
            padding: 1.25rem 1rem;
            vertical-align: middle;
            border-bottom: 1px solid #e8ecf0;
            color: #4a5568;
        }
        .detail-table tr:last-child td { border-bottom: none; }

        /* ── DATA BOXES ── */
        .data-box {
            border-left: 3px solid var(--brand-green) !important;
            border-radius: 12px !important;
        }

        /* ── DOCUMENTS ── */
        .document-item {
            border-radius: 12px !important;
            border: 1px solid #e8ecf0 !important;
        }

        /* ── HOVER TRANSITIONS ── */
        .transition-hover { transition: all 0.2s ease-in-out; }
        
        .data-box:hover, .document-item:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 24px rgba(0,0,0,0.06) !important;
            border-color: #d1d5db !important;
        }
        .document-item:hover .document-action i { color: var(--brand-green); }
        .transition-color { transition: color 0.2s ease-in-out; }

        /* ── BUTTONS ── */
        .btn-primary {
            background-color: var(--brand-green);
            border-color: var(--brand-green);
            border-radius: 8px;
        }
        .btn-primary:hover {
            background-color: #157a48;
            border-color: #157a48;
        }

        /* ── CUSTOM MODAL ── */
        .custom-modal-backdrop {
            position: fixed; top: 0; left: 0; width: 100%; height: 100%;
            background: rgba(0,0,0,0.6); z-index: 1050;
            display: flex; align-items: center; justify-content: center;
            backdrop-filter: blur(3px); 
        }
        .custom-modal-dialog {
            background: #fff; border-radius: 16px; width: 100%; max-width: 450px;
            overflow: hidden; animation: popIn 0.3s ease-out forwards;
            transform: scale(0.9); opacity: 0;
        }
        .custom-modal-header { padding: 1.25rem 1.5rem; border-bottom: 1px solid #f1f3f4; }
        .custom-modal-footer { padding: 1rem 1.5rem; background: #f8f9fa; display: flex; justify-content: center; gap: 12px; }
        
        @keyframes popIn {
            to { transform: scale(1); opacity: 1; }
        }

        /* ── PRINT OPTIMIZATION ── */
        @media print {
            .header-actions, .btn { display: none !important; }
            .card { box-shadow: none !important; border: 1px solid #eee !important; }
            .bg-primary-soft, .bg-light { background-color: transparent !important; }
            body { background-color: #fff !important; }
            .data-box { border: 1px solid #eee !important; page-break-inside: avoid; }
        }

        @keyframes pulse-green {
            0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
            70% { box-shadow: 0 0 0 10px rgba(16, 185, 129, 0); }
            100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }
        .pulse-green { animation: pulse-green 2s infinite; }
    </style>
@stop

@section('js')
    <script>
        // --- Custom Cancellation Modal Logic ---
        function openCancelModal(message) {
            document.getElementById('cancelModalMessage').innerText = message;
            document.getElementById('customCancelModal').style.display = 'flex';
        }

        function closeCancelModal() {
            document.getElementById('customCancelModal').style.display = 'none';
        }

        function submitCancelForm() {
            event.target.disabled = true;
            event.target.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Cancelling...';
            document.getElementById('cancelApplicationForm').submit();
        }

        window.onclick = function(event) {
            var modal = document.getElementById('customCancelModal');
            if (event.target == modal) {
                closeCancelModal();
            }
        }

       
    </script>
    
    {{-- --- RAZORPAY POPUP LOGIC --- --}}
    @if(session('razorpay_order'))
        <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                const ORDER = @json(session('razorpay_order'));
                const PREFILL = @json(['name' => auth()->user()->name ?? 'Agent', 'email' => auth()->user()->email ?? '', 'contact' => auth()->user()->phone ?? auth()->user()->mobile_number ?? '']);

                var options = {
                    "key": ORDER.key_id,
                    "amount": ORDER.amount,
                    "currency": ORDER.currency,
                    "name": "EasyTax",
                    "description": "Application Payment Retry",
                    "order_id": ORDER.order_id,
                    "handler": function (response) {
                        // 1. Create a hidden form when payment succeeds
                        var form = document.createElement('form');
                        form.method = 'POST';
                        form.action = '{{ route('payment.success') }}';

                        // 2. Add CSRF Token
                        var csrfToken = document.createElement('input');
                        csrfToken.type = 'hidden';
                        csrfToken.name = '_token';
                        csrfToken.value = '{{ csrf_token() }}';
                        form.appendChild(csrfToken);

                        // 3. Add Razorpay Verification Data
                        for (const [key, value] of Object.entries(response)) {
                            var input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = key;
                            input.value = value;
                            form.appendChild(input);
                        }

                        // 4. Add Application ID
                        if (ORDER.application_id) {
                            var appId = document.createElement('input');
                            appId.type = 'hidden';
                            appId.name = 'application_id';
                            appId.value = ORDER.application_id;
                            form.appendChild(appId);
                        }

                        // 5. Submit the form to backend
                        document.body.appendChild(form);
                        form.submit();
                    },
                    "modal": {
                        "ondismiss": function() {
                            var form = document.createElement('form');
                            form.method = 'POST';
                            form.action = '{{ route('payment.failure') }}';

                            var csrf = document.createElement('input');
                            csrf.type = 'hidden';
                            csrf.name = '_token';
                            csrf.value = '{{ csrf_token() }}';
                            form.appendChild(csrf);

                            var orderInput = document.createElement('input');
                            orderInput.type = 'hidden';
                            orderInput.name = 'razorpay_order_id';
                            orderInput.value = ORDER.order_id;
                            form.appendChild(orderInput);

                            document.body.appendChild(form);
                            form.submit();
                        }
                    },
                    "prefill": PREFILL,
                    "theme": {
                        "color": "#1E9C5D"
                    }
                };

                // Launch the Razorpay Window
                var rzp1 = new Razorpay(options);
                rzp1.on('payment.failed', function (response){
                    alert("Payment Failed: " + (response.error ? response.error.description : 'Transaction failed'));
                });
                setTimeout(function() { rzp1.open(); }, 300);
            });
        </script>
    @endif
@stop