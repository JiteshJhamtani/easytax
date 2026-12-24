<!doctype html>
<html><head><meta charset="utf-8"><style>
body{font:12px DejaVu Sans;color:#172f43}h2{color:#116448}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border:1px solid #d4e4dc;text-align:left;padding:6px;word-wrap:break-word}th{background:#edfaf2;width:35%}
</style></head><body>
<h2>{{ $application->service?->name }} #{{ $application->id }}</h2>
<table>
@foreach($application->form_data ?? [] as $key=>$value)
    @if(is_scalar($value) && !preg_match('/^_|password|login|credential|secret|otp|token|admin_/i',$key))
        <tr><th>{{ Str::headline($key) }}</th><td>{{ $value }}</td></tr>
    @endif
@endforeach
</table>
<h2>Submitted documents</h2>
@foreach($files as $file)<p>{{ $file->getCustomProperty('label') }} · #{{ $file->id }}</p>@endforeach
</body></html>
