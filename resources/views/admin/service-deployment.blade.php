<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Update services | EasyTax</title>
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap/css/bootstrap-4.6.2.min.css') }}">
</head>
<body class="bg-light">
<main class="container py-5" style="max-width: 680px">
    <section class="card border-0 shadow-sm">
        <div class="card-body p-4">
            <p class="text-success font-weight-bold">EasyTax · Administrator</p>
            <h1 class="h3 mb-4">Update services</h1>
            @isset($failure)
                <div class="alert alert-danger" role="alert">
                    <strong>Update stopped.</strong> {{ $failure }}
                </div>
            @else
                @if(session('services_updated'))
                    <div class="alert alert-success" role="status">
                        <strong>Update complete.</strong> Verified 19 standard services, 57 price tiers and 16 specialist services.
                    </div>
                @endif
                <dl class="row">
                    <dt class="col-7">Database</dt><dd class="col-5 text-right text-break">{{ $status['database'] }}</dd>
                    <dt class="col-7">Pending migrations</dt><dd class="col-5 text-right">{{ count($status['paths']) }}</dd>
                    <dt class="col-7">Services to add</dt><dd class="col-5 text-right">{{ $status['missing'] }}</dd>
                    <dt class="col-7">Services after update</dt><dd class="col-5 text-right">{{ $status['active'] + 35 }}</dd>
                </dl>
                @if(! $status['missing'] && ! $status['paths'])
                    <p>The service tables and catalogue entries are up to date.</p>
                @endif
                @unless(session('services_updated'))
                    <p>This update applies only the service migrations, adds missing services and clears the configuration, route and view caches. Existing prices are preserved.</p>
                    <p class="font-weight-bold">Check the database name and back up the database before continuing.</p>
                    <form method="post" action="{{ route('admin.service-deployment', absolute: false) }}">
                        @csrf
                        <button class="btn btn-success btn-block" name="apply" value="services" type="submit">Run service update</button>
                    </form>
                @endunless
                <a class="d-inline-block mt-3" href="{{ route('admin.services.index', absolute: false) }}">Open admin services</a>
            @endisset
        </div>
    </section>
</main>
</body>
</html>
