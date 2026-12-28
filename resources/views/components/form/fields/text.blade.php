<div class="form-group" data-field="{{ $field->name }}">
    <label for="{{ $field->name }}">{{ $field->label }} @if ($field->required)<span class="required">*</span>@endif</label>
    <input type="text" name="{{ $field->name }}" id="{{ $field->name }}" value="{{ old($field->name) }}" class="form-control"
        placeholder="{{ $field->placeholder }}" @required($field->required)
        @if (request()->attributes->has('rate_card') && isset(\App\Services\FormValidator::CATALOGUE_PATTERNS[$field->name]))
            pattern="{{ \App\Services\FormValidator::CATALOGUE_PATTERNS[$field->name] }}"
            @if ($field->name === 'account_number') inputmode="numeric" @endif
            @if ($field->name === 'contact_phone') inputmode="tel" @endif
        @endif
        @if ($field->name === 'date_of_birth' && request()->route('slug') === 'itr-filing') inputmode="numeric" maxlength="10" @endif
        @if (in_array($field->name, ['mobile', 'aadhaar_number', 'pin_code'], true)) inputmode="numeric" @endif>
    @if ($field->name === 'aadhaar_number' && request()->route('slug') === 'itr-filing')
        <small>Need help finding your Aadhaar or enrolment number?
            <a href="https://myaadhaar.uidai.gov.in/retrieve-eid-uid" target="_blank" rel="noopener noreferrer">Search here!</a>
        </small>
    @endif
    @if ($field->name === 'pin_code' || str_starts_with($field->name, 'ifsc_code'))
        <small class="lookup-status" aria-live="polite"></small>
    @endif
    @error($field->name)<div class="error">{{ $message }}</div>@enderror
</div>
