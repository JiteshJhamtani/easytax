@if(isset($receipt['government']))
    <section class="card p-3 mb-3">
        <h2 class="h5">Payment breakdown</h2>
        <p class="mb-2">{{ $receipt['reason'] }}</p>
        <table class="table table-sm mb-0">
            <tbody>
                @foreach(['total'=>'Total fee','commission'=>'Commission deducted','payable'=>'Net payment'] as $key=>$label)
                    <tr><th scope="row">{{ $label }}</th><td class="text-right">₹{{ number_format($receipt[$key]/100,2) }}</td></tr>
                @endforeach
            </tbody>
        </table>
        @if(($itemized ?? false) || $receipt['government'] || $receipt['portal_tax'])
            <details class="mt-2" @if($itemized ?? false) open @endif>
                <summary class="font-weight-bold">What’s included in the total fee?</summary>
                <p class="my-2">{{ $receipt['charge_label'] }}</p>
                <table class="table table-sm mb-0">
                    <tbody>
                        @foreach(['fee'=>'Professional fee','government'=>'Government / portal fee','portal_tax'=>'Portal GST'] as $key=>$label)
                            @if($receipt[$key] || ($key === 'government' && ($itemized ?? false)))
                                <tr><th scope="row">{{ $label }}</th><td class="text-right">₹{{ number_format($receipt[$key]/100,2) }}</td></tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </details>
        @endif
    </section>
@endif
