@if($tierForms)
    <section class="card-box p-4 mb-4">
        <h2 class="h5">Tiered services</h2>
        <p class="text-muted">Set professional fees only. The system adds government charges at checkout without changing your margin. Set each package separately for {{ $selectedSubAgentId ? 'the selected member' : 'your agency' }}. Leave both fields blank to inherit the amounts shown in grey. Individual rates take priority over agency defaults. Review your rates whenever EasyTax publishes a new revision.</p>
        @if($errors->any())
            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
        @endif
        @foreach($tierForms as $slug => $form)
            <details class="border-top py-2" @if(old('service') === $slug) open @endif>
                <summary class="font-weight-bold py-2">{{ $form['name'] }}</summary>
                <form action="{{ route('agent.team-pricing.tiers', $slug) }}" method="POST" class="tier-pricing">
                    @csrf
                    <input type="hidden" name="sub_agent_id" value="{{ $selectedSubAgentId }}">
                    <input type="hidden" name="service" value="{{ $slug }}">
                    <input type="hidden" name="version" value="{{ $form['version'] }}">
                    @foreach($form['tiers'] as $key => $tier)
                        <fieldset class="row align-items-center py-2 mx-0" data-cost="{{ $tier['cost'] }}">
                            <div class="col-lg-4">
                                <strong>{{ $tier['label'] }}</strong>
                                <div>Your cost ₹{{ number_format($tier['cost']/100, 2) }}</div>
                            </div>
                            @foreach(['fee' => 'Sub-agent price', 'commission' => 'Commission'] as $field => $label)
                                @php
                                    $saved = $tier[$field] === null ? '' : $tier[$field]/100;
                                    $previous = old('service') === $slug && old('version') == $form['version'] ? old("rates.$key.$field", $saved) : $saved;
                                @endphp
                                <label class="col-6 col-lg-2">{{ $label }} (₹)
                                    <input class="form-control" type="number" step="0.01" min="{{ $field === 'fee' ? 1 : 0 }}" name="rates[{{ $key }}][{{ $field }}]"
                                           value="{{ is_numeric($previous) ? $previous : '' }}" placeholder="{{ number_format($tier['inherited'][$field]/100, 2, '.', '') }}">
                                </label>
                            @endforeach
                            <output class="col-lg-4" aria-live="polite"></output>
                        </fieldset>
                    @endforeach
                    <button type="submit" class="btn btn-success my-2">Save {{ $form['name'] }} rates</button>
                </form>
            </details>
        @endforeach
    </section>
@endif
