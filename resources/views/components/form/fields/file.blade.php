@php
    $other = $field->maxFiles > 1;
    $key = str_replace(['[', ']'], ['.', ''], $field->name);
@endphp
<div class="form-group" data-field="{{ $field->name }}">
    <label>{{ $field->label }} @if ($field->required)<span class="required">*</span>@endif</label>
    <div class="upload-box">
        <i class="fas fa-paperclip"></i>
        <span>Choose file</span>
        <input type="file" name="{{ $field->name }}{{ $other ? '[]' : '' }}" @if($other) multiple @endif data-max-file="{{ $field->maxKb * 1024 }}" data-limit="{{ $field->maxFiles }}" aria-label="{{ $field->label }}"
            @if ($field->options) accept="{{ collect($field->options)->map(fn ($ext) => '.'.$ext)->implode(',') }}" @endif
            @required($field->required)>
    </div>
    <small>
        @if ($other) Up to {{ $field->maxFiles }} files · @endif Max file size {{ $field->maxKb / 1024 }} MB
        {{ strtoupper(implode(', ', $field->options)) }}
    </small>
    <button class="clear-upload" type="button" hidden>Remove</button>
    <small class="upload-status" role="status"></small>
    <button type="button" class="retry-upload intake-button" hidden>Retry / फिर प्रयास करें</button>
    <small class="file-warning" role="status"></small>
    <a hidden class="file-preview" target="_blank" rel="noopener">Preview</a>
    @error($key.'.*')<div class="error">{{ $message }}</div>@enderror
    @error($key)<div class="error">{{ $message }}</div>@enderror
</div>
