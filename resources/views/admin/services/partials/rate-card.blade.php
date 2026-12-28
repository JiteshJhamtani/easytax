@if(session('rates_message'))
    <p class="alert alert-success" role="status">{{ session('rates_message') }}</p>
@endif
@if($errors->any())
    <ul class="alert alert-danger pl-4" role="alert">
        @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
@endif
@if (!$editor['available'])
    <p class="alert alert-warning">Rate editing is unavailable until the pricing tables are installed.</p>
@elseif ($editor['rates'] && $canEdit)
    <details class="rate-editor" @if($errors->any()) open @endif>
        <summary>Fees and commissions · Draft {{ $editor['revision'] }} · {{ $editor['published'] ? 'Published revision '.$editor['published']['version'] : 'Unpublished' }}</summary>
        @if ($editor['published'])
            <h2 class="h6 mt-3">Professional fees after commission, before filing charges</h2>
            <ul>
                @foreach ($editor['published']['rates'] as $rate)
                    <li>{{ $rate['label'] }} · Agent ₹{{ number_format(($rate['fee_paise'] - $rate['commission_paise']) / 100, 2) }}</li>
                @endforeach
            </ul>
        @endif
        <form method="POST" action="{{ route('admin.services.preview.rates', $slug) }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $editor['revision'] }}">
            <p>Enter professional fees in rupees. Agents manage their own team rates under Team Pricing. Publishing a new revision resets team overrides for this service. Coupons are unavailable for these services.</p>
            @if($editor['official'])
                <fieldset>
                    <legend>Government and portal charges</legend>
                    <p>These pass through at cost. Check the <a href="{{ config("government_fees.$slug.source") }}" target="_blank" rel="noopener noreferrer">fee schedule</a> before changing amounts. The preview estimates professional fees only.</p>
                    <div class="rate-fields">
                        @foreach($editor['official'] as $code => $value)
                            <label>{{ config("government_fees.$slug.rates.$code.0") }} (₹)
                                <input class="form-control" name="official[{{ $code }}]" type="number" step="0.01" min="0" required value="{{ $value }}">
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @foreach ($editor['rates'] as $key => $row)
                <fieldset>
                    <legend>{{ $row['label'] }}</legend>
                    <div class="rate-fields">
                        @if(isset($row['through']))
                            <label>Upper limit (inclusive)
                                <input class="form-control" name="rates[{{ $key }}][through]" type="number" min="1" required
                                    value="{{ $previousRates[$key]['through'] ?? $row['through'] }}" @readonly($slug === 'food-licence')>
                            </label>
                        @endif
                        <label>Commission type
                            <select name="rates[{{ $key }}][type]" class="form-control">
                                <option value="flat">Flat (₹)</option>
                                <option value="percentage" @selected(($previousRates[$key]['type'] ?? $row['type'] ?? 'flat') === 'percentage')>Percentage (%)</option>
                            </select>
                        </label>
                        @foreach (['fee' => 'Agent fee (₹)', 'commission' => 'Agent commission'] as $field => $label)
                            <label>{{ $label }}
                                <input class="form-control" type="number" step="0.01" min="{{ str_ends_with($field, 'fee') ? 1 : 0 }}"
                                    name="rates[{{ $key }}][{{ $field }}]" value="{{ data_get($previousRates, "$key.$field", $row[$field] ?? '') }}" @required($field === 'fee')>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endforeach
            <button class="btn btn-outline-primary" name="operation" value="draft">Save draft</button>
            @if ($service['review'])
                <p class="mt-3">Specialist review required. These drafts cannot be published for automatic checkout.</p>
            @else
                <label class="d-block mt-3"><input type="checkbox" name="approved" value="1"> I approve all rates and commissions above for agent checkout.</label>
                <button class="btn btn-success" name="operation" value="publish">Approve and publish</button>
            @endif
            @if ($editor['published'])
                <button class="btn btn-outline-danger" name="operation" value="withdraw" formnovalidate>Withdraw from catalogue</button>
            @endif
        </form>
    </details>
@endif
