<form method="POST" action="{{ route('applications.store', $form->service()->slug) }}" enctype="multipart/form-data"
    data-schema="{{ json_encode(\App\Services\FormSchema::metadata(config('service_forms.'.$form->service()->slug))) }}"
    data-match="{{ route('services.client-match', $form->service()->slug) }}"
    data-upload="{{ route('services.draft.upload', $form->service()->slug) }}"
    data-chunk="{{ \App\Services\ChunkedUpload::partSize() }}" data-max-file="5242880"
    class="agent-form" data-save="{{ route('services.draft.store', $form->service()->slug) }}" data-old="{{ session()->hasOldInput() ? 1 : 0 }}" data-pin="{{ route('services.lookup.pincode', 'CODE') }}" data-ifsc="{{ route('services.lookup.ifsc', 'CODE') }}">
    @csrf
    <input type="hidden" name="draft_id" value="{{ old('draft_id', (string) Str::uuid()) }}">
    <small class="intake-save-status" role="status">{{ old('draft_id') ? 'Check saved attachments and re-enter passwords before submitting.' : '' }}</small>
    @if (is_string(old('draft_id')))
        @foreach(app(\App\Services\DraftAttachments::class)->listing(auth()->id(),$form->service()->slug,old('draft_id')) as $name=>$entry)
            <input type="hidden" data-retained="{{ $name }}" data-file-count="{{ count($entry['items']) }}" data-files="{{ implode(', ',array_column($entry['items'],'name')) }}" name="retained[{{ $name }}]" value="{{ $entry['revision'] }}" disabled>
        @endforeach
    @endif
    @if ($form->service()->slug === 'itr-filing')
        @include('components.form.itr')
    @else
        @if(in_array($form->service()->slug,['gst-registration','gst-return-filing','gst-annual-package','msme-udyam-registration']))
            <div class="returning-client" hidden>
                <strong>Returning customer found</strong>
                <button type="button" class="intake-button" data-client-url="{{ route('services.previous-client',$form->service()->slug) }}">Autofill client details</button>
                <small role="status"></small>
            </div>
        @endif
        @foreach ($form->sections() as $section)
            {!! $section->render() !!}
        @endforeach
        @unless ($form->service()->slug === 'gst-return-filing')
            @include('components.form.remarks')
        @endunless
    @endif
    <div class="upload-overall" data-upload-progress data-custom-language hidden>
        <div><span role="status"></span><strong></strong></div>
        <progress max="100" value="0"></progress>
    </div>
    <div class="alert alert-danger" data-upload-error role="alert" hidden></div>
    <div id="identity-proofs" hidden class="form-section"></div>
    @if ($form->service()->slug === 'gst-registration')
        <fieldset class="form-section gst-choice" data-gst-consent="{{ $form->service()->whatsapp_number_field ?: 'mobile' }}" aria-labelledby="gst-question" aria-describedby="gst-recipient">
            <div class="gst-question">
                <i class="fab fa-whatsapp" aria-hidden="true"></i>
                <div>
                    <strong id="gst-question">Want a GST filing reminder on WhatsApp? <span class="text-danger">*</span></strong>
                    <small id="gst-recipient">One message from EasyTax 10 days after registration<span data-gst-number></span>.</small>
                </div>
            </div>
            <div class="gst-options">
                <label><input type="radio" name="gst_reminder_choice[]" value="yes" autocomplete="off" required> Yes, remind me</label>
                <label><input type="radio" name="gst_reminder_choice[]" value="no" autocomplete="off" required> No thanks</label>
            </div>
            @error('gst_reminder_choice')<div class="text-danger" role="alert">{{ $message }}</div>@enderror
        </fieldset>
    @endif
    <label class="intake-choice"><input type="checkbox" name="skip_history" value="1" @checked(old('skip_history'))> Exclude this application from future autofill</label>
    <div class="intake-submit">
        <a class="mobile-fees" href="#fee-summary">View fees</a>
        @if(request()->attributes->get('rate_card')['review'] ?? false)
            <button type="submit" disabled><span>Request a quote</span></button>
        @else
            <button type="submit" disabled><span data-pay-action>Submit &amp; Pay</span> <span data-pay-action>₹<span id="mobile-payable"></span></span>@if(request()->attributes->has('rate_card'))<span data-review-action hidden>Request a quote</span>@endif</button>
        @endif
    </div>
</form>
