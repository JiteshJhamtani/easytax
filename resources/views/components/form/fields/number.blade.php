<div class="form-group" data-field="{{ $field->name }}">
    <label for="{{ $field->name }}">
        {{ $field->label }}
        @if ($field->required)
            <span class="required">*</span>
        @endif
    </label>

    <input type="number" name="{{ $field->name }}" value="{{ old($field->name) }}" class="form-control" id="{{ $field->name }}" @required($field->required) placeholder="{{ $field->placeholder }}"
        @if (request()->attributes->has('rate_card') && preg_match('/^integer\|min:(\d+)\|max:(\d+)$/D', $field->validation ?? '', $bounds))
            min="{{ $bounds[1] }}" max="{{ $bounds[2] }}" step="1"
        @endif
        @if ($field->name === 'monthly_bill_count') min="0" step="1" aria-describedby="bill-count-help" @endif>
    @if ($field->name === 'monthly_bill_count')
        <small id="bill-count-help" class="form-text text-muted">Uploads suggest one bill per file. Adjust this to the expected number of bills in one month, even for quarterly filing.</small>
    @endif

    @error($field->name)
        <div class="error">{{ $message }}</div>
    @enderror
</div>
