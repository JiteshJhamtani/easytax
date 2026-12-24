<div class="form-group" data-field="{{ $field->name }}">
    <label for="{{ $field->name }}">{{ $field->label }} @if ($field->required)<span class="required">*</span>@endif</label>

    <textarea name="{{ $field->name }}" class="form-control" id="{{ $field->name }}" @required($field->required) placeholder="{{ $field->placeholder }}">{{ old($field->name) }}</textarea>

    @error($field->name)
        <div class="error">{{ $message }}</div>
    @enderror
</div>
