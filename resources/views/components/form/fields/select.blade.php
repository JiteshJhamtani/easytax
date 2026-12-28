@php
    $radio = count($field->options) <= 3 && !in_array($field->name, ['itr_year_1', 'state'], true);
    $hint = match ($field->name) {
        'has_business' => 'Business, freelance work, online gaming or other income',
        'has_capital_gains' => 'Sale of property, shares or mutual funds',
        default => '',
    };
@endphp
<div class="form-group" data-field="{{ $field->name }}">
    <label id="label-{{ $field->name }}" @unless($radio) for="{{ $field->name }}" @endunless>
        {{ $field->label }}
        @if ($field->required)<span class="required">*</span>@endif
    </label>
    @if ($hint)<small>{{ $hint }}</small>@endif
    @if ($radio)
        <div class="intake-radios" role="radiogroup" aria-labelledby="label-{{ $field->name }}">
            @foreach ($field->options as $value => $label)
                <div class="custom-control">
                    <input type="radio" id="{{ $field->name }}_{{ $value }}" name="{{ $field->name }}" value="{{ $value }}"
                        @checked((string) old($field->name, request()->attributes->get('income_suggestion') === $field->name ? 'yes' : null) === (string) $value) @required($field->required)>
                    <label for="{{ $field->name }}_{{ $value }}">{{ $label }}{{ match ($label) { 'Yes' => ' (हाँ)', 'No' => ' (नहीं)', 'Not sure' => ' (पता नहीं)', default => '' } }}</label>
                </div>
            @endforeach
        </div>
    @else
        <select id="{{ $field->name }}" name="{{ $field->name }}" class="form-control" @required($field->required)>
            <option value="">Select</option>
            @foreach ($field->options as $value => $label)
                <option value="{{ $value }}" @if(in_array($value,$field->disabledYears,true)) disabled data-paused @endif @selected(old($field->name) == $value)>{{ $label }}</option>
            @endforeach
        </select>
    @endif
    @error($field->name)<div class="error">{{ $message }}</div>@enderror
</div>
