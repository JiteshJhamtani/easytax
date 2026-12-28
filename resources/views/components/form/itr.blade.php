@php
    $fields = collect($form->sections())->flatMap(fn ($section) => $section->fields)->keyBy('name');
    $render = fn (string $key) => $fields->pull($key)?->render();
    $bankType = $fields->get('bank_account_type');
    $currentYear = collect($fields->get('itr_year_1')?->options)->first();
    $incomeGroups = [
        'has_business' => ['business_name', 'turnover', 'business_amount', 'other_income_amount', 'documents[profit_loss_statement]', 'documents[balance_sheet]'],
        'has_capital_gains' => ['documents[broker_statement]'],
        'has_salary' => ['salary_amount', 'documents[form_16]'],
    ];
@endphp
<section class="form-section">
    <h3><i class="fas fa-users"></i> Client details</h3>
    <div class="form-grid client-grid">
        @foreach (['pan_number', 'aadhaar_number', 'date_of_birth', 'father_name', 'first_name', 'last_name', 'type_user', 'mobile', 'email', 'pin_code', 'address'] as $key)
            {!! $render($key) !!}
        @endforeach
    </div>
    <div class="returning-client" hidden>
        <strong>Returning customer found</strong>
        <button type="button" class="intake-button" data-client-url="{{ route('services.returning-client') }}">Autofill client &amp; bank details</button>
        <small role="status"></small>
    </div>
    <div class="location-fields">
        {!! $render('state') !!}
        {!! $render('city') !!}
        <div class="form-group">
            <label>Country</label>
            <label class="intake-choice"><input type="radio" checked name="country" value="India"> India</label>
        </div>
    </div>
</section>
<section class="form-section">
    <h3><i class="fas fa-landmark"></i> Bank accounts</h3>
    @foreach (range(1, 4) as $index)
        @php
            $suffix = $index === 1 ? '' : '_'.$index;
        @endphp
        @continue(!$fields->has('bank_account_number'.$suffix))
        <div class="form-grid bank-row" @if ($index > 1 && !old('bank_account_number'.$suffix) && !old('ifsc_code'.$suffix) && !old('bank_account_type'.$suffix)) hidden @endif>
            {!! $render('ifsc_code'.$suffix) !!}
            {!! $render('bank_account_number'.$suffix) !!}
            @if ($fields->has('bank_account_type'.$suffix))
                {!! $render('bank_account_type'.$suffix) !!}
            @elseif ($bankType)
                @php
                    $type = clone $bankType;
                    $type->name .= $suffix;
                @endphp
                {!! $type->render() !!}
            @endif
            <div class="bank-main">
                <label class="intake-choice">
                    <input type="radio" name="primary_bank" value="{{ $index }}" @checked(old('primary_bank', 1) == $index) required>
                    Main bank account
                </label>
                @if ($index > 1)
                    <button type="button" data-remove-bank aria-label="Remove bank {{ $index }}"><i class="fas fa-times"></i></button>
                @endif
            </div>
        </div>
    @endforeach
    <button type="button" class="intake-button add-bank">Add More Banks +</button>
</section>
<section class="form-section">
    <div class="year-panel">
        Financial / tax year
        <div class="year-options">
            <label class="intake-choice"><input type="radio" name="year_mode" value="back"> Back year (ITR-U)</label>
            <label class="intake-choice"><input type="radio" name="year_mode" value="current"> Current year · {{ $currentYear }}</label>
        </div>
        {!! $render('itr_year_1') !!}
    </div>
    <h3><i class="fas fa-briefcase"></i> Main income source of client</h3>
    @if(request()->attributes->has('income_suggestion'))
        <p>One income source was preselected. Check it and select all other applicable sources.</p>
    @endif
    <p id="income-period" aria-live="polite">Select a financial year to see its income period.</p>
    @foreach ($incomeGroups as $source => $dependents)
        <div class="income-card">
            {!! $render($source) !!}
            <div class="form-grid upload-grid">
                @foreach ($dependents as $key)
                    {!! $render($key) !!}
                @endforeach
            </div>
        </div>
    @endforeach
    <div class="income-threshold">{!! $render('income_over_250k') !!}</div>
</section>
<section class="form-section contact-choice">
    <label class="intake-choice"><input type="checkbox" name="call_agent_only" value="1" @checked(old('call_agent_only'))> Call the agent only</label>
</section>
@include('components.form.remarks')
<section class="form-section">
    <h3><i class="fas fa-file-alt"></i> Documents (if available)</h3>
    @if ($fields->has('documents[other_documents]'))
        <div class="form-grid upload-grid" id="other-files">
            {!! $render('documents[other_documents]') !!}
        </div>

    @endif
    <div class="form-grid upload-grid location-fields">
        @foreach (['documents[pan]', 'documents[aadhaar]', 'documents[bank_statement]'] as $key)
            {!! $render($key) !!}
        @endforeach
        @foreach ($fields->where('type', 'file') as $field)
            {!! $render($field->name) !!}
        @endforeach
    </div>
    {!! $render('it_password') !!}
</section>
@foreach ($form->sections() as $section)
    @if (collect($section->fields)->contains(fn ($field) => $fields->has($field->name)))
        <section class="form-section schema-section">
            <h3><i class="fas fa-list"></i> @if($section->labelHi)<span data-custom-language data-heading-hi="{{ $section->labelHi }}">{{ $section->label }}</span>@else{{ $section->label }}@endif</h3>
            <div class="form-grid">
                @foreach ($section->fields as $field)
                    {!! $render($field->name) !!}
                @endforeach
            </div>
        </section>
    @endif
@endforeach
<label class="intake-choice authorization">
    <input type="checkbox" name="applicant_authorization" required value="1">
    I confirm that I am authorized to file this return for the applicant.
</label>
