@extends('layouts.agent')

@section('title', $service->name . ' Application | Agent Portal')

@section('css')
    <link rel="stylesheet" href="{{ asset('assets/css/agent-intake.css') }}?v={{ filemtime(public_path('assets/css/agent-intake.css')) }}">
@endsection

@section('content')
@php
    $intakeTitle = match ($service->slug) {
        'itr-filing' => 'Income Tax Return Form',
        'gst-registration' => 'GST Registration Form',
        'gst-return-filing' => 'GST Return Filing Form',
        'gst-annual-package' => 'Annual GST Package',
        default => $service->name,
    };
@endphp
<div class="service-view-wrapper intake" data-service="{{ $service->slug }}">
    <div class="intake-sheet">
        <div class="intake-tools">
            <a href="{{ route('services.index') }}"><i class="fas fa-arrow-left"></i> Service Catalog</a>
        </div>
        <div class="intake-title">
            <h1>{{ $intakeTitle }}</h1>
            <div class="intake-actions">
                <button type="button" class="intake-button" id="intake-language" value="en" lang="hi">
                    <i class="fas fa-globe" aria-hidden="true"></i><span>हिन्दी</span>
                </button>
                <a class="intake-button" href="#fee-summary">View fees <i class="fas fa-arrow-down" aria-hidden="true"></i></a>
            </div>
        </div>
        @if(config('service_forms.'.$service->slug.'.banner_url'))
            <img class="intake-banner" src="{{ config('service_forms.'.$service->slug.'.banner_url') }}" alt="{{ $service->name }}">
        @endif
        @if (count($giftMilestones ?? []))
            <section class="intake-rewards">
                <x-milestone-tracker :milestones="$giftMilestones" />
            </section>
        @endif
        @if ($service->slug === 'gst-return-filing')
            <a class="intake-package" href="{{ route('services.show', 'gst-annual-package') }}">Need year-round filing? Open Annual GST Package <i class="fas fa-arrow-right"></i></a>
        @endif
        @if (session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif
        @if ($errors->any())
            <ul class="alert alert-danger pl-5" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif

        @if ($drafts)
            <form action="{{ route('services.draft.resume', $service->slug) }}" method="POST" class="intake-resume">
                @csrf
                <select name="draft_id" required aria-label="Saved drafts" class="form-control">
                    <option value="">Saved drafts (7 days)</option>
                    @foreach ($drafts as $id => $timestamp)
                        <option value="{{ $id }}" @selected(old('draft_id') === $id)>{{ date('d M Y, h:i A', $timestamp) }} · {{ substr($id, 0, 6) }}</option>
                    @endforeach
                </select>
                <button class="intake-button" type="submit">Resume</button>
                <a class="intake-button" href="{{ route('services.show', $service->slug) }}">New application</a>
            </form>
        @endif
        @foreach ($suggestions as $name => $values)
            <datalist id="recent-{{ $name }}" data-suggestions="{{ $name }}">
                @foreach ($values as $value)
                    <option value="{{ $value }}"></option>
                @endforeach
            </datalist>
        @endforeach
        @if($clients->isNotEmpty())
            <details class="intake-rewards">
                <summary>Recent clients</summary>
                <input type="search" class="form-control" id="client-filter" placeholder="Name or last four characters of PAN or mobile">
                <ul>@foreach($clients as $client)<li>{{ $client }}</li>@endforeach</ul>
            </details>
        @endif
        @if ($card['review'] ?? false)
            <section class="intake-rewards" id="fee-summary">
                <strong>Specialist review</strong>
                <p>Submit the details and documents now. Review the work, fees and commission before accepting and paying once.</p>
            </section>
        @elseif ($card ?? null)
            <section class="intake-rewards" id="rate-info" data-url="{{ route('services.quote', $service->slug) }}"
                data-fields="{{ json_encode(array_keys($card['definition']['pricing'])) }}" data-version="{{ $card['version'] }}">
                <strong>One payment for the selected work</strong>
                <p>Choose the work you need to see the total fee and your commission. Tax liabilities, penalties and future renewals are outside this payment.</p>
                <span role="status" data-rate-status></span>
                <button type="button" class="intake-button" data-rate-retry hidden>Retry pricing</button>
            </section>
        @endif
        {!! $form->render() !!}

        @unless($card['review'] ?? false)
        <section class="form-section" id="fee-summary" tabindex="-1">
            <h3><i class="fas fa-coins"></i> Fee summary</h3>
            <strong>{{ $service->name }}</strong>
            <table aria-live="polite">
                <tbody>
                    <tr><th>Total Fee</th><td>₹<span id="calc-total">{{ ($card ?? null) ? '—' : number_format($service->price, 2) }}</span></td></tr>
                    <tr><th>Base Commission</th><td>₹<span id="calc-comm">{{ ($card ?? null) ? '—' : number_format($commissionAmount, 2) }}</span></td></tr>
                    <tr id="promo-row" class="d-none">
                        <th>Promo Bonus (<span id="applied-promo-name"></span>)</th>
                        <td>+ ₹<span id="promo-bonus-amount"></span></td>
                    </tr>
                    <tr><th>Total Payable Now</th><td>₹<span id="calc-deduct">{{ ($card ?? null) ? '—' : number_format($amountToPay, 2) }}</span></td></tr>
                </tbody>
            </table>
            @if($card ?? null)
                <div id="included-fees" hidden>
                    <details>
                        <summary>What’s included in the total fee?</summary>
                        <table>
                            <tbody>
                                <tr><th scope="row">Professional fee</th><td>₹<span id="calc-professional">—</span></td></tr>
                                <tr id="government-row" hidden><th scope="row">Government / portal fee <small class="d-block" id="charge-label"></small></th><td>₹<span id="calc-government">—</span></td></tr>
                                <tr id="portal-tax-row" hidden><th scope="row">Portal GST</th><td>₹<span id="calc-portal-tax">—</span></td></tr>
                            </tbody>
                        </table>
                    </details>
                    <small>By submitting, you authorise EasyTax to pay the included filing charges on the applicant’s behalf.</small>
                </div>
            @endif
            @if (in_array($service->slug, ['itr-filing', 'gst-return-filing', 'gst-registration', 'gst-annual-package'], true))
                <div class="intake-promo">
                    <input id="promo-code-input" class="form-control text-uppercase" placeholder="Enter promo code" aria-label="Promo code">
                    <button class="intake-button" type="button" id="apply-promo-btn">Apply</button>
                </div>
                <small id="promo-message" aria-live="polite"></small>
            @endif
        </section>
        @endunless
    </div>
</div>
@endsection
@section('js')
    <script src="https://checkout.razorpay.com/v1/checkout.js"></script>
    <script src="{{ asset('assets/js/agent-upload.js') }}?v={{ filemtime(public_path('assets/js/agent-upload.js')) }}"></script>
    <script src="{{ asset('assets/js/intake-hindi.js') }}?v={{ filemtime(public_path('assets/js/intake-hindi.js')) }}"></script>
    <script src="{{ asset('assets/js/form-conditions.js') }}?v={{ filemtime(public_path('assets/js/form-conditions.js')) }}"></script>
    <script src="{{ asset('assets/js/agent-intake.js') }}?v={{ filemtime(public_path('assets/js/agent-intake.js')) }}"></script>

    {{-- ── MAIN FORM BRAIN ── --}}
    <script>
        // ── 1. GLOBAL VARIABLES & PRICING RULES ──
        const pricingRules = @js(\App\Services\ApplicationPricing::rules($service));
        const higherBillBand = @js(\App\Services\ApplicationPricing::HIGHER_BILL_BAND);
        const serviceSlug = @js($service->slug);
        const hasCustomSubAgentPricing = @json($hasCustomSubAgentPricing ?? false);
        let appliedPromoBonus = 0;

       // ── 2. SMART TOOLTIP INJECTION ENGINE ──
        function injectTooltips() {
            const helpers = {
                'has_salary': 'Include salary from all employers for this financial year.',
                'mobile': 'Enter the client’s ten-digit mobile number.',
                'type_user': 'Select Self for your own return or Customer for a client.',
                'father_name': 'Enter the name as shown on PAN.',
                'date_of_birth': 'Use the date of birth on PAN.',
                'last_name': 'Use the surname on PAN. Enter a single name here.',
                'first_name': 'Leave blank for a single name.',
                'email': 'Use the client’s email address.',
                'pin_code': 'Enter six digits to look up the state and city.',
                'pan_number': 'Enter the ten-character PAN.',
                'aadhaar_number': 'Enter the Aadhaar or enrolment number without spaces.',
                'has_capital_gains': 'Did the client sell property, gold, shares, or mutual funds this year?',
                'has_business': 'Does the client own a shop, trade, or work as a freelancer?',
                'turnover': 'Total sales or earnings from the business before expenses.',
                'it_password': 'Optional. Leave blank if unavailable.',
                
                // Bank Details
                'ifsc_code': 'Found on the client\'s bank passbook or cheque leaf.',
                'bank_account_number': 'We need this so the Income Tax Dept knows where to send the refund.',
                
                // Documents
                'form_16': 'Ask the salaried client for the PDF their HR department gave them.',
                'broker_statement': 'Download from apps like Zerodha, Groww, or AngelOne.',
                'profit_loss_statement': 'A summary of business income and expenses.',
                'balance_sheet': 'Required for formal business accounts.',
                'pan': 'Upload a clear, readable photo of the PAN card front.',
                'aadhaar': 'Upload a clear photo of the Aadhaar card.'
            };

            Object.keys(helpers).forEach(function(fieldName) {
                let $fields = $('[name*="' + fieldName + '"]');
                
                $fields.each(function() {
                    let $label = $(this).closest('.form-group').find('label').first();
                    
                    if($label.length && $label.find('.tax-tooltip-icon').length === 0) {
                        
                        let safeContent = helpers[fieldName].replace(/"/g, '&quot;');
                        
                        $label.append(` 
                            <i class="fas fa-question-circle text-primary tax-tooltip-icon ml-1" 
                               tabindex="0" 
                               data-toggle="popover" 
                               data-trigger="hover focus" 
                               data-placement="top" 
                               data-content="${safeContent}" 
                               style="cursor: pointer; font-size: 0.85rem;">
                            </i>
                        `);
                    }
                });
            });

            try {
                $('[data-toggle="popover"]').popover();
            } catch (error) {
                console.warn("Bootstrap popover unavailable. Using standard tooltips.");
                $('.tax-tooltip-icon').each(function() {
                    $(this).attr('title', $(this).attr('data-content'));
                });
            }
        }
        // ── 3. SMART CONDITIONAL LOGIC ──
        function initSmartFormLogic() {
            const form = document.querySelector('.agent-form');
            for (const card of form.querySelectorAll('.income-card')) {
                const trigger = card.querySelector('input, select');
                const details = card.querySelector('.form-grid');
                if (!trigger) continue;

                const update = () => {
                    const active = form.elements.namedItem(trigger.name).value === 'yes';
                    details.hidden = !active;
                    for (const field of details.querySelectorAll('input, select, textarea')) {
                        field.disabled = !active || field.closest('[data-schema-hidden="true"]') !== null;
                        if (!active && field.type === 'radio') field.checked = false;
                        if (!active && field.type === 'file' && (field.files.length || field.dataset.retained)) {
                            field.value = '';
                            field.dispatchEvent(new Event('change', {bubbles:true}));
                        }
                        if (!active && field.type !== 'radio') field.value = '';
                        if (!active && field.type === 'file') {
                            field.setCustomValidity('');
                            const group = field.closest('.form-group');
                            group.querySelector('.upload-box span').replaceChildren(intakeText('Choose file', document.getElementById('intake-language').value === 'hi'));
                            group.querySelector('.clear-upload').hidden = true;
                        }
                    }
                };
                card.addEventListener('change', update);
                update();
            }
        }

        function updateReturnFields(form) {
            if (serviceSlug === 'itr-filing') {
                const year = form.elements.itr_year_1;
                const previousYear = year?.value && year.value !== year.options[1]?.value;
                form.querySelectorAll('[name="income_over_250k"]').forEach(option => {
                    option.disabled = Boolean(previousYear && option.value !== 'yes');
                    option.closest('.custom-control').hidden = option.disabled;
                    if (option.disabled) option.checked = false;
                });
            }
            if (serviceSlug === 'gst-annual-package') {
                const fields = form.elements;
                if (!fields.frequency_of_return.value) fields.frequency_of_return.value = 'monthly';
                const quarterly = fields.frequency_of_return.value === 'quarterly';
                const start = fields.starting_quarter;
                start.closest('.form-group').hidden = !quarterly;
                start.disabled = !quarterly;
                start.required = quarterly;
            }
            if (serviceSlug !== 'gst-return-filing') return;

            const fields = form.elements;
            if (!fields.gst_type.value) fields.gst_type.value = 'regular';
            const regular = fields.gst_type.value === 'regular';
            const ranges = regular ? ['nil', 'upto_35', 'above_35'] : ['nil_turnover', 'with_turnover'];
            const frequencies = regular ? ['monthly', 'quarterly', 'annual'] : ['quarterly', 'annual_gstr4'];
            for (const [select, allowed] of [[fields.annual_turnover_range, ranges], [fields.frequency_of_return, frequencies]]) {
                for (const option of select.options) {
                    option.hidden = option.disabled = Boolean(option.value && !allowed.includes(option.value));
                }
                if (!allowed.includes(select.value)) select.value = allowed[0];
            }
            for (const [name, frequency] of [['month', 'monthly'], ['quarter', 'quarterly']]) {
                const select = fields[name];
                const active = fields.frequency_of_return.value === frequency;
                select.closest('.form-group').hidden = !active;
                select.disabled = !active;
                select.required = active;
                if (!active) select.value = '';
            }
            const attachment = fields.namedItem('documents[return_doc_1]');
            if (attachment) {
                attachment.required = !attachment.dataset.retained && !['nil', 'nil_turnover'].includes(fields.annual_turnover_range.value);
                const indicator = attachment.closest('.form-group').querySelector('.required');
                if (indicator) indicator.hidden = !attachment.required;
            }
        }

        function initMonthlyBills(form) {
            const count = form.elements.monthly_bill_count;
            if (!count) return;
            let manual = count.value !== '';
            count.addEventListener('input', () => {
                manual = count.value !== '';
                calculateDynamicPrice();
            });
            const uploads = form.querySelectorAll('input[type="file"][name^="documents[bill_doc_"]');
            uploads.forEach(upload => upload.addEventListener('change', () => {
                if (manual) return;
                count.value = Array.from(uploads).reduce((sum, input) => sum + input.files.length, 0);
                calculateDynamicPrice();
            }));
        }

        function calculateDynamicPrice() {
            if (document.getElementById('rate-info')) return;
            const form = document.querySelector('.agent-form');
            const inputs = form.elements;
            const value = name => {
                if (serviceSlug === 'gst-return-filing' && name === 'plan') return 'one_time';
                if (serviceSlug === 'gst-annual-package' && name === 'turnover') {
                    const bills = inputs.monthly_bill_count.valueAsNumber;
                    if (!Number.isInteger(bills) || bills < 0) return '';
                    return bills >= higherBillBand ? 'more_than_15' : 'less_than_15';
                }
                return inputs.namedItem(name)?.value ?? '';
            };
            const match = pricingRules.find(rule =>
                Object.entries(rule.when).every(([name, expected]) => value(name) === expected)
            );
            const useRule = match && !hasCustomSubAgentPricing;
            const finalTotal = useRule ? match.price : @js((float) $service->price);
            const companyMinimum = match ? match.price - match.commission : @js((float) $companyMinimum);
            const agentMinimum = @js((float) $agentMinimum);
            const baseComm = useRule
                ? Math.max(0, Math.min(match.commission, finalTotal - agentMinimum))
                : @js((float) $commissionAmount);
            const walletDeduct = Math.max(agentMinimum, companyMinimum - appliedPromoBonus);

            $('#calc-total').text(finalTotal.toFixed(2));
            $('#calc-comm').text(baseComm.toFixed(2));
            $('#calc-deduct,#mobile-payable').text(walletDeduct.toFixed(2));
        }

        // ── 7. OTHER DYNAMIC HIDE/SHOW ENGINE (Directors/Partners) ──
        function applyDynamicHideShow() {
            const form = document.querySelector('.agent-form');
            for (const kind of ['member','director','partner']) {
                const count = form.elements.namedItem('number_of_' + kind + 's');
                if (!count) continue;
                const update = () => {
                    const total = count.disabled ? 0 : Number(count.value);
                    for(const group of form.querySelectorAll('[data-field]')) {
                        const key = group.dataset.field;
                        const index = key.match(new RegExp('^'+kind+'_(\\d+)_')) || key.match(/^documents\[.+_(\d+)\]$/);
                        if(!index) continue;
                        group.dataset.countHidden = String(Number(index[1]) > total);
                        const visible = group.dataset.countHidden !== 'true' && group.dataset.schemaHidden !== 'true';
                        group.hidden = !visible;
                        for(const input of group.querySelectorAll('input,select,textarea')) {
                            input.disabled = !visible;
                            if (!visible && input.type==='file' && input.files.length) {
                                input.value='';
                                input.dispatchEvent(new Event('change',{bubbles:true}));
                            }
                        }
                    }
                };
                form.addEventListener('change',e=>{
                    if([count.name,'membership_mode'].includes(e.target.name)) update();
                });
                update();
            }
        }


        // ── 🟢 THE MASTER INITIALIZER (RUNS ON PAGE LOAD) 🟢 ──
        $(document).ready(function() {
            // FIX THE MODAL FREEZE BUG: Move the modal safely out of the nested wrapper
            $('#cheatSheetModal').appendTo('body');

            // 1. Build the UI
            initAgentIntake(document.querySelector(".agent-form"));
            injectTooltips();
            initSmartFormLogic();
            initMonthlyBills(document.querySelector(".agent-form"));
            applyDynamicHideShow();

            const form = document.querySelector('.agent-form');
            $(form).on('change', 'select, input[type="radio"]', function() {
                updateReturnFields(form);
                calculateDynamicPrice();
            });
            updateReturnFields(form);
            calculateDynamicPrice();
            const rateInfo = document.getElementById('rate-info');
            if (rateInfo) {
                initServiceQuote(form, rateInfo);
            } else {
                form.querySelector('.intake-submit button').disabled = false;
            }

            // 4. Setup Coupon Logic
            $('#apply-promo-btn').on('click', function() {
                let codeInput = $('#promo-code-input').val().toUpperCase().trim();
                let $btn = $(this);
                let $msg = $('#promo-message');

                if (!codeInput) return;
                const checkout = form.querySelector('.intake-submit button');
                if (checkout.disabled) return;
                checkout.disabled = true;

                $btn.html('<i class="fas fa-spinner fa-spin"></i>').prop('disabled', true);
                $msg.removeClass('text-danger text-success').addClass('text-muted').text("Verifying code...");

                fetch('/agent/validate-coupon', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({ 
                        code: codeInput,
                        service_slug: '{{ $service->slug }}' 
                    })
                })
                .then(response => response.json())
                .then(data => {
                    $btn.html('Apply');
                    if (data.valid) {
                        appliedPromoBonus = parseFloat(data.bonus);
                        $('#promo-row').removeClass('d-none');
                        $('#applied-promo-name').text(data.code);
                        $('#promo-bonus-amount').text(appliedPromoBonus.toFixed(2));
                        calculateDynamicPrice();

                        if($('#hidden-coupon-input').length === 0) {
                            $('.agent-form').append('<input type="hidden" name="applied_coupon" id="hidden-coupon-input" value="'+data.code+'">');
                        } else {
                            $('#hidden-coupon-input').val(data.code);
                        }

                        $('#promo-code-input').prop('disabled', true);
                        $msg.removeClass('text-muted text-danger').addClass('text-success font-weight-bold').html('<i class="fas fa-check-circle"></i> Promo applied successfully!');
                    } else {
                        $btn.prop('disabled', false);
                        $msg.removeClass('text-muted text-success').addClass('text-danger').text(data.message || "Invalid or expired promo code.");
                    }
                })
                .catch(error => {
                    $btn.html('Apply').prop('disabled', false);
                    $msg.removeClass('text-muted text-success').addClass('text-danger').text("Connection error. Try again.");
                })
                .finally(() => { checkout.disabled = false; });
            });

        }); // END MASTER INITIALIZER

    </script>
    
    {{-- ── 9. RAZORPAY GATEWAY INVOCATION ── --}}
    @if (session('razorpay_order'))
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                const ORDER = @json(session('razorpay_order'));

                const options = {
                    key: ORDER.key_id,
                    amount: ORDER.amount,
                    currency: ORDER.currency,
                    order_id: ORDER.order_id,
                    name: 'EasyTax',
                    description: 'Application Processing Fee',
                    handler: function(response) {
                        const form = document.createElement('form');
                        form.method = 'POST';
                        form.action = '{{ route('payment.success') }}';

                        const csrf = document.createElement('input');
                        csrf.type = 'hidden';
                        csrf.name = '_token';
                        csrf.value = '{{ csrf_token() }}';
                        form.appendChild(csrf);

                        for (const [key, value] of Object.entries(response)) {
                            const input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = key;
                            input.value = value;
                            form.appendChild(input);
                        }

                        document.body.appendChild(form);
                        form.submit();
                    },
                    modal: {
                        ondismiss: function() {
                            const form = document.createElement('form');
                            form.method = 'POST';
                            form.action = '{{ route('payment.failure') }}';

                            const csrf = document.createElement('input');
                            csrf.type = 'hidden';
                            csrf.name = '_token';
                            csrf.value = '{{ csrf_token() }}';
                            form.appendChild(csrf);

                            const orderInput = document.createElement('input');
                            orderInput.type = 'hidden';
                            orderInput.name = 'razorpay_order_id';
                            orderInput.value = ORDER.order_id;
                            form.appendChild(orderInput);

                            document.body.appendChild(form);
                            form.submit();
                        }
                    },
                    theme: { color: '#1E9C5D' }
                };

                const rzp = new Razorpay(options);
                setTimeout(() => { rzp.open(); }, 300);
            });
        </script>
    @endif
@endsection
