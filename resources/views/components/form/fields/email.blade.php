<div class="form-group" data-field="{{ $field->name }}">
    <label for="{{ $field->name }}">
        {{ $field->label }}
        @if ($field->required)
            <span class="required">*</span>
        @endif
    </label>

    <input type="email" name="{{ $field->name }}" value="{{ old($field->name) }}" class="form-control" id="{{ $field->name }}" @required($field->required) placeholder="{{ $field->placeholder }}">

    @error($field->name)
        <div class="error">{{ $message }}</div>
    @enderror
</div>
