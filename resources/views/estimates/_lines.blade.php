{{-- An estimate's lines, read only: the current ones (estimates/show) or a
     version as it was sent (estimates/version).
     $lines: EstimateLineItem::snapshot() arrays, each with approval_status
     (null: not decided); $totals: subtotal, sscl_amount, vat_amount,
     tax_amount, grand_total; $currency; $taxable. --}}
@php
    $decisions = ['approved' => 'success', 'rejected' => 'danger', 'amended' => 'warning', 'pending' => 'secondary'];
    $money = fn ($v) => number_format((float) $v, 2);
    $plain = fn ($v) => (string) (float) $v;
    $span  = $taxable ? 6 : 5;
@endphp
<div class="table-responsive">
    <table class="table table-sm align-middle mb-0" style="min-width:680px;">
        <thead class="table-light">
            <tr>
                <th class="ps-3">#</th>
                <th>Repair</th>
                <th>Size</th>
                <th class="text-end">Labour</th>
                <th class="text-end">Material</th>
                @if($taxable)<th class="text-center">Tax</th>@endif
                <th class="text-end">Amount</th>
                <th class="text-center pe-3">Decision</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lines as $line)
            <tr>
                <td class="ps-3 text-muted small">{{ $loop->iteration }}</td>
                <td class="small">
                    <div class="fw-semibold">{{ $line['component'] }}</div>
                    <div class="d-flex flex-wrap gap-1 align-items-center">
                        <span class="badge bg-light text-dark border font-monospace" title="{{ $line['location_label'] }}">{{ $line['location'] ?? '-' }}</span>
                        @foreach(['component_code', 'damage_code', 'repair_code'] as $key)
                        <span class="badge bg-light text-dark border font-monospace" title="{{ $line[$key]['name'] ?? '' }}">{{ $line[$key]['code'] ?? '-' }}</span>
                        @endforeach
                        @if($line['responsibility'] ?? null)
                        <span class="badge bg-primary-subtle text-primary-emphasis border"
                              title="{{ $line['responsibility']['name'] }}: {{ ! empty($line['is_yard_cost']) ? "the yard's own cost" : ($line['bill_to'] ?? 'no customer chosen') }}">Party {{ $line['responsibility']['code'] }}</span>
                        @endif
                        @if($line['wash_scope'])
                        <span class="badge bg-info-subtle text-info border">{{ ucfirst($line['wash_scope']) }} wash</span>
                        @endif
                    </div>
                    <div class="text-muted" style="font-size:.72rem;">
                        @if($line['price_source'] === 'none')
                            <span class="text-danger">No price.</span> {{ $line['price_note'] }}
                        @elseif($line['price_source'] === 'typed' && $line['tariff_material'] === null)
                            Priced by hand
                        @elseif($line['price_source'] === 'typed')
                            Tariff price changed: it was {{ (float) $line['tariff_labor_rate'] > 0 ? $plain($line['tariff_hours']) . ' h × ' . $money($line['tariff_labor_rate']) . ' + ' : '' }}{{ $money($line['tariff_material']) }}
                        @elseif($line['price_source'] === 'washing')
                            Washing tariff
                        @else
                            {{ $line['tariff_item'] }}{{ $line['item_chosen'] ? ' (chosen by hand)' : '' }}
                        @endif
                        @if($line['override_reason'])
                            <div><strong>Reason:</strong> {{ $line['override_reason'] }}{{ $line['override_by_name'] ? ' (' . $line['override_by_name'] . ')' : '' }}</div>
                        @endif
                    </div>
                    @if($line['is_default_price'])
                    <span class="badge bg-warning-subtle text-warning-emphasis border">Default price</span>
                    @endif
                </td>
                <td class="small text-nowrap">{{ $line['size_label'] }}</td>
                <td class="small text-end text-nowrap">
                    @php $hours = (float) $line['std_labor_hours']; @endphp
                    {{ $line['price_is_flat'] ? 'Flat price' : ((float) $line['labor_amount'] > 0 ? $money($line['labor_amount']) : '-') }}
                    @if($hours > 0)
                    <div class="text-muted" style="font-size:.7rem;">{{ $plain($hours) }} h {{ $line['price_is_flat'] ? 'planned' : '× ' . $money($line['labor_rate']) }}</div>
                    @endif
                </td>
                <td class="small text-end">{{ (float) $line['material_amount'] > 0 ? $money($line['material_amount']) : '-' }}
                    @if((float) $line['ancillary_amount'] > 0)<div class="text-muted" style="font-size:.7rem;">+ {{ $money($line['ancillary_amount']) }} ancillary</div>@endif
                </td>
                @if($taxable)
                <td class="text-center small">
                    @if($line['tax_code'] && empty($line['is_yard_cost']))
                    <span class="badge bg-light text-dark border" title="SSCL {{ $plain($line['tax1_rate']) }}% · VAT {{ $plain($line['tax2_rate']) }}%">{{ $line['tax_code'] }}</span>
                    @else - @endif
                </td>
                @endif
                <td class="text-end fw-semibold small text-nowrap">{{ $money($line['line_amount']) }}</td>
                <td class="text-center pe-3">
                    @php $decision = $line['approval_status'] ?: 'pending'; @endphp
                    <span class="badge bg-{{ $decisions[$decision] ?? 'secondary' }}">{{ $decision === 'amended' ? 'Sent back' : ucfirst($decision) }}</span>
                </td>
            </tr>
            @endforeach
        </tbody>
        <tfoot class="table-light small">
            <tr>
                <td colspan="{{ $span }}" class="text-end fw-semibold">Subtotal</td>
                <td class="text-end fw-semibold text-nowrap">{{ $money($totals['subtotal']) }}</td><td></td>
            </tr>
            @if($taxable)
            <tr><td colspan="{{ $span }}" class="text-end text-muted">SSCL</td><td class="text-end text-nowrap">{{ $money($totals['sscl_amount']) }}</td><td></td></tr>
            <tr><td colspan="{{ $span }}" class="text-end text-muted">VAT</td><td class="text-end text-nowrap">{{ $money($totals['vat_amount']) }}</td><td></td></tr>
            @else
            <tr><td colspan="{{ $span }}" class="text-end text-muted">Tax</td><td class="text-end">Exempt</td><td></td></tr>
            @endif
            <tr class="table-primary">
                <td colspan="{{ $span }}" class="text-end fw-bold">Total</td>
                <td class="text-end fw-bold text-nowrap">{{ $currency }} {{ $money($totals['grand_total']) }}</td><td></td>
            </tr>
        </tfoot>
    </table>
</div>
