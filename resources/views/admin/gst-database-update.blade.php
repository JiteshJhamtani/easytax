<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>GST database update | EasyTax UAT</title>
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/css/bootstrap-4.6.2.min.css') }}">
</head>
<body class="container bg-light">
<div class="card my-4">
    <div class="card-body">
        <h3>GST database update · UAT</h3>
        <p>This update adds reminder tracking and customer consent. It sends no messages.</p>
        @foreach ($checks as $label => $ready)
            <p>{{ $label }} <strong class="{{ $ready ? 'text-success' : 'text-warning' }}">{{ $ready ? 'Ready' : 'Pending' }}</strong></p>
        @endforeach
        @if ($failed)
            <div class="alert alert-danger">Update could not be confirmed. Refresh to check progress. If still pending, check the Laravel logs.</div>
        @elseif (in_array(false, $checks, true))
            <form method="POST" action="{{ route('admin.gst-database-update') }}">
                @csrf
                <button class="btn btn-primary" type="submit" name="apply" value="1">Apply pending GST migrations</button>
            </form>
        @else
            <a href="{{ route('admin.gst-reminders.index') }}">Open GST reminders</a>
        @endif
    </div>
</div>
</body>
</html>
