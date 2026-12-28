@php
    $reviewer=in_array(strtoupper(auth()->user()->role),['ADMIN','SUPER_ADMIN'],true)
        || (strtoupper(auth()->user()->role)==='TEAM' && (int)$application->assigned_to===auth()->id());
    $owner=auth()->user()->isAgent() && (int)($application->sub_agent_id ?? $application->agent_id)===auth()->id();
    $paid=$application->payment_status===\App\Enums\PaymentStatus::PAID;
    $open=$paid && !in_array($application->status?->value,['COMPLETED','REJECTED','CANCELLED']);
    $submitted=$application->media->filter(fn($file)=>$file->getCustomProperty('field_name')===$file->collection_name);
    $groups=$submitted->filter(fn($file)=>$reviewer || !$file->getCustomProperty('superseded_by'))->groupBy(function($file) use($application){
        if (preg_match('/_(\d+)$/',$file->collection_name,$match)) {
            foreach(['partner','member','director'] as $role){
                $key=$role.'_'.$match[1].'_name';
                if(isset($application->form_data[$key])) return ucfirst($role).' '.$match[1].' · '.$application->form_data[$key];
            }
        }
        return 'Application';
    });
@endphp
@if($reviewer || $owner)
<details class="card p-3 mb-3" @if($application->status?->value==='DOCUMENTS_REQUIRED') open @endif>
    <summary class="font-weight-bold">Application summary and document review</summary>
    <div class="my-2">
        <a class="btn btn-outline-success btn-sm" href="{{ route('application.files.export',[$application,'pdf']) }}">Summary PDF</a>
        <a class="btn btn-outline-success btn-sm" href="{{ route('application.files.export',[$application,'zip']) }}">All current files and summary (ZIP)</a>
    </div>
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @foreach($groups as $heading=>$group)
        <h6 class="text-success mt-3">{{ $heading }}</h6>
        @foreach($group as $file)
            <div class="py-2 border-top">
                <a href="{{ route($scope.'.documents.download',$file->id) }}">{{ $file->getCustomProperty('label') }} · #{{ $file->id }}</a>
                @if($file->getCustomProperty('superseded_by'))
                    <small>Replaced by #{{ $file->getCustomProperty('superseded_by') }}</small>
                    @continue
                @endif
                @if($file->getCustomProperty('verified_by'))<small class="text-success">Verified</small>@endif
                @if($file->getCustomProperty('correction'))
                    <p class="text-danger mb-1">{{ $file->getCustomProperty('correction') }}</p>
                    @if($owner && $open)
                        @once
                            <script src="{{ asset('assets/js/agent-upload.js') }}?v={{ filemtime(public_path('assets/js/agent-upload.js')) }}"></script>
                        @endonce
                        <form action="{{ route('application.files.update',[$application,$file->id]) }}" method="POST" enctype="multipart/form-data"
                              data-replacement="{{ $file->collection_name }}" data-upload="{{ route('services.draft.upload', ['slug' => $application->service->slug, 'application' => str_starts_with($application->service->slug, \App\Services\ServiceRateCard::PREFIX) ? $application->id : null]) }}"
                              data-chunk="{{ \App\Services\ChunkedUpload::partSize() }}">
                            @csrf
                            <input type="hidden" name="draft_id" value="{{ Str::uuid() }}">
                            <progress data-replacement-progress aria-label="Replacement upload" max="100" value="0" hidden></progress>
                            <small class="upload-status" role="status"></small>
                            <button type="button" class="retry-upload btn btn-sm btn-outline-success" hidden>Retry</button>
                            <input type="file" name="replacement" data-max-file="{{ \App\Services\FormSchema::maxKilobytes(collect(config("service_forms.{$application->service->slug}.documents"))->firstWhere('name', $file->collection_name) ?? []) * 1024 }}" required>
                            <button class="btn btn-sm btn-success" name="operation" value="replace">Replace file</button>
                        </form>
                    @endif
                @elseif($reviewer && $paid)
                    <form class="d-flex flex-wrap mt-1" action="{{ route('application.files.update',[$application,$file->id]) }}" method="POST">
                        @csrf
                        @if(in_array($file->collection_name,\App\Services\ClientIdentity::KEYS,true) && !$file->getCustomProperty('verified_by'))
                            <button class="btn btn-sm btn-outline-success mr-2" name="operation" value="verify">Verify identity proof</button>
                        @endif
                        @if($open)
                            <input name="reason" class="form-control form-control-sm w-auto" maxlength="500" placeholder="Reason for correction">
                            <button class="btn btn-sm btn-outline-secondary ml-1" name="operation" value="request">Request replacement</button>
                        @endif
                    </form>
                @endif
            </div>
        @endforeach
    @endforeach
</details>
@endif
