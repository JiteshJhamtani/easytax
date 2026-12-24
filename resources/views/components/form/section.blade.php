@php
    $icon = match (true) {
        str_contains($section->label, 'Bank') => 'landmark',
        str_contains($section->label, 'Business') => 'briefcase',
        str_contains($section->label, 'Document') => 'file-alt',
        str_contains($section->label, 'Return') => 'calendar-alt',
        default => 'users',
    };
@endphp
<section class="form-section schema-section">
    <h3><i class="fas fa-{{ $icon }}"></i> @if($section->labelHi)<span data-custom-language data-heading-hi="{{ $section->labelHi }}">{{ $section->label }}</span>@else{{ $section->label }}@endif</h3>
    <div @class(['form-grid', 'upload-grid' => $icon === 'file-alt'])>
        @foreach ($section->fields as $field)
            {!! $field->render() !!}
        @endforeach
    </div>
</section>
