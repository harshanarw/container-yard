<!DOCTYPE html>
<html lang="en">
{{-- The estimate as a PDF file (App\Services\EstimateDocument::pdf, dompdf):
     for downloads and attached to the e-mail. $doc is customer-safe; show
     nothing that is not in it. The page number is added there.
     dompdf has no flex or grid: tables only. --}}
<head>
    <meta charset="UTF-8">
    <title>Estimate {{ $doc['estimate_no'] }}</title>
    <style>
        @page { margin: 11mm 11mm 16mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8px; line-height: 1.35; color: #222; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        .mono { font-family: 'DejaVu Sans Mono', monospace; }
        .r { text-align: right; }
        .nw { white-space: nowrap; }
        .muted { color: #666; }

        .banner { border: 1.5px solid #b45309; background: #fffbeb; color: #92400e; padding: 5px 8px;
                  text-align: center; font-size: 9px; font-weight: bold; margin-bottom: 8px; }

        .info { margin-bottom: 9px; }
        .info > tbody > tr > td { width: 50%; vertical-align: top; border: 1px solid #cbd5e1; padding: 5px 7px; }
        .info .row td { padding: 1px 0; vertical-align: top; }
        .info .row td.k { color: #666; width: 34%; }
        .info .row td.v { font-weight: bold; }

        .lines thead { display: table-header-group; }
        .lines tr { page-break-inside: avoid; }
        .lines th { background: #1a56db; color: #fff; text-align: left; padding: 4px; font-size: 7px; }
        .lines td { padding: 4px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .lines th.r { text-align: right; }
        .lines .code { font-family: 'DejaVu Sans Mono', monospace; font-weight: bold; font-size: 7.5px; }
        .lines .small { font-size: 7px; color: #555; }
        .lines .approved { color: #15803d; }
        .lines .rejected { color: #b91c1c; }
        .lines .amended { color: #b45309; }

        .sums { margin-top: 8px; page-break-inside: avoid; }
        .sums > tbody > tr > td { vertical-align: top; }
        .box td { padding: 3px 6px; border-bottom: 1px solid #e2e8f0; }
        .box .total td { background: #e8f0fe; border-top: 1.5px solid #1a56db; font-weight: bold; font-size: 9.5px; }
        .box .agreed td { background: #dcfce7; font-weight: bold; }

        .text { margin-top: 9px; }
        .text h3 { font-size: 8px; color: #1a56db; margin: 0 0 2px; text-transform: uppercase; }
        .text div { white-space: pre-line; font-size: 7.5px; }

        .foot { position: fixed; bottom: -9mm; left: 0; right: 26mm; border-top: 1px solid #cbd5e1;
                padding-top: 3px; font-size: 6.5px; color: #737373; }
    </style>
</head>
<body>
@php
    $money = fn ($v) => number_format((float) $v, 2);
    $plain = fn ($v) => (string) (float) $v;
    $totals = $doc['totals'];
    $decided = array_sum(array_diff_key($doc['decisions']['counts'], ['pending' => 0])) > 0;
    $agreed = $doc['decisions']['approved'];
    $version = $doc['version_no'] > 1 ? ' version ' . $doc['version_no'] : '';
@endphp

<div class="foot">
    {{ $company->company_name }} · Estimate {{ $doc['estimate_no'] }}{{ $version }} · Printed {{ now()->format('d M Y H:i') }}
    · &copy; {{ $company->software_provider ?? 'CYM Software' }}
</div>

@include('partials.pdf-letterhead', ['title' => 'REPAIR ESTIMATE', 'company' => $company, 'verifyUrl' => $doc['verify_url']])

@if($doc['is_draft'])
<div class="banner">DRAFT - NOT YET SENT TO THE CUSTOMER. PRICES MAY CHANGE.</div>
@elseif($doc['notice'])
<div class="banner">{{ mb_strtoupper($doc['notice']) }}</div>
@endif

@php
    $columns = [
        [
            'Container' => $doc['container_no'],
            'Size / type' => $doc['equipment'] . ($doc['iso_code'] ? " (ISO {$doc['iso_code']})" : ''),
            'Customer' => $doc['customer'],
            'Contact' => $doc['contact'],
            'E-mail' => $doc['customer_email'],
            'Survey' => $doc['survey_no'],
            'Job' => implode(' · ', array_filter([$doc['job_no'], $doc['job_type']])),
        ],
        [
            'Estimate no.' => $doc['estimate_no'],
            'Version' => $doc['version_no'],
            'Status' => $doc['status_label'],
            'Estimate date' => $doc['estimate_date']->format('d M Y'),
            'Original date' => $doc['original_date']?->format('d M Y'),
            'Valid until' => $doc['valid_until']->format('d M Y'),
            'Currency' => $doc['currency'] . ($doc['usd_rate'] ? ' (1 USD = ' . number_format($doc['usd_rate'], 4) . ')' : ''),
            'Tax' => $doc['taxable'] ? null : 'Exempt - no SSCL or VAT',
        ],
    ];
@endphp
<table class="info"><tbody><tr>
    @foreach($columns as $column)
    <td><table class="row">
        @foreach(array_filter($column, fn ($v) => $v !== null && $v !== '') as $label => $value)
        <tr><td class="k">{{ $label }}</td><td class="v">{{ $value }}</td></tr>
        @endforeach
    </table></td>
    @endforeach
</tr></tbody></table>

<table class="lines">
    <thead>
        <tr>
            <th style="width:3%">#</th>
            <th style="width:7%">Location</th>
            <th style="width:5%">Comp.</th>
            <th style="width:5%">Dam.</th>
            <th style="width:5%">Rep.</th>
            <th style="width:5%">Party</th>
            <th style="width:19%">Description</th>
            <th style="width:14%">Size</th>
            <th class="r" style="width:5%">Hours</th>
            <th class="r" style="width:7%">Rate / h</th>
            <th class="r" style="width:8%">Labour</th>
            <th class="r" style="width:8%">Material</th>
            <th class="r" style="width:9%">Amount</th>
        </tr>
    </thead>
    <tbody>
        @foreach($doc['lines'] as $line)
        <tr>
            <td class="muted">{{ $line['no'] }}</td>
            <td class="code">{{ $line['location'] ?? '-' }}</td>
            <td class="code">{{ $line['component'] ?? '-' }}</td>
            <td class="code">{{ $line['damage'] ?? '-' }}</td>
            <td class="code">{{ $line['repair'] ?? '-' }}</td>
            <td class="code">{{ $line['responsibility']['code'] ?? '-' }}</td>
            <td>
                <strong>{{ $line['description'] }}</strong>
                @if($line['work'])<div class="small">{{ $line['work'] }}</div>@endif
                @if($line['location_label'])<div class="small">{{ $line['location_label'] }}</div>@endif
                @if($line['note'])<div class="small">{{ $line['note'] }}</div>@endif
                @if($decided)<div class="small {{ $line['decision'] }}"><strong>{{ $line['decision_label'] }}</strong></div>@endif
            </td>
            <td>{{ $line['size'] }}</td>
            <td class="r">{{ $line['hours'] > 0 ? $plain($line['hours']) : '-' }}</td>
            <td class="r">{{ $line['flat'] ? 'Flat' : ($line['rate'] > 0 ? $money($line['rate']) : '-') }}</td>
            <td class="r">{{ $line['labour'] > 0 ? $money($line['labour']) : '-' }}</td>
            <td class="r">{{ $line['material'] > 0 ? $money($line['material']) : '-' }}
                @if($line['other'] > 0)<div class="small">+ {{ $money($line['other']) }} other</div>@endif
            </td>
            <td class="r nw"><strong>{{ $money($line['amount']) }}</strong></td>
        </tr>
        @endforeach
    </tbody>
</table>

<table class="sums"><tbody><tr>
    <td style="width:46%; padding-right:12px;">
        @if($totals['labour'] + $totals['material'] > 0)
        <table class="box">
            @if($totals['labour'] > 0)
            <tr><td>Labour{{ $totals['hours'] > 0 ? ' (' . $plain($totals['hours']) . ' h)' : '' }}</td><td class="r">{{ $money($totals['labour']) }}</td></tr>
            @endif
            <tr><td>Material and flat prices</td><td class="r">{{ $money($totals['material']) }}</td></tr>
            @if($totals['other'] > 0)<tr><td>Other</td><td class="r">{{ $money($totals['other']) }}</td></tr>@endif
        </table>
        @endif
        <div class="muted" style="margin-top:4px; font-size:7px;">Locations are ISO 9897. Component, damage and repair codes are IICL / CEDEX; party codes are IICL TB 002 (CRG, UNK and N/A are the yard's).</div>
    </td>
    <td>
        <table class="box">
            <tr><td>Subtotal</td><td class="r">{{ $money($totals['subtotal']) }}</td></tr>
            @if($totals['sscl'] > 0)<tr><td>SSCL</td><td class="r">{{ $money($totals['sscl']) }}</td></tr>@endif
            @if($totals['vat'] > 0)<tr><td>VAT</td><td class="r">{{ $money($totals['vat']) }}</td></tr>@endif
            @if($totals['other_tax'] > 0)<tr><td>Tax</td><td class="r">{{ $money($totals['other_tax']) }}</td></tr>@endif
            <tr class="total"><td>GRAND TOTAL</td><td class="r nw">{{ $doc['currency'] }} {{ $money($totals['grand_total']) }}</td></tr>
            @if($decided)
            <tr class="agreed"><td>APPROVED{{ ($doc['decisions']['counts']['pending'] ?? 0) ? ' SO FAR' : '' }}{{ $agreed['total'] != $agreed['subtotal'] ? ', WITH TAX' : '' }}</td><td class="r nw">{{ $doc['currency'] }} {{ $money($agreed['total']) }}</td></tr>
            @endif
        </table>
    </td>
</tr></tbody></table>

@if($doc['parties'])
<table class="lines sums">
    <thead><tr>
        <th>Responsible party</th>
        @if($doc['party'] === null)<th>Billed to</th>@endif
        <th class="r" style="width:9%">Hours</th><th class="r" style="width:13%">Labour</th><th class="r" style="width:13%">Material</th>
        <th class="r" style="width:13%">Tax</th><th class="r" style="width:15%">Total</th>
    </tr></thead>
    <tbody>
        @foreach($doc['parties'] as $party)
        <tr>
            <td><span class="code">{{ $party['code'] }}</span> {{ $party['name'] }}</td>
            @if($doc['party'] === null)<td>{{ $party['billed_to'] }}</td>@endif
            <td class="r">{{ $party['hours'] > 0 ? $plain($party['hours']) : '-' }}</td>
            <td class="r">{{ $money($party['labour']) }}</td><td class="r">{{ $money($party['material']) }}</td>
            <td class="r">{{ $money($party['tax']) }}</td><td class="r"><strong>{{ $money($party['total']) }}</strong></td>
        </tr>
        @endforeach
    </tbody>
</table>
@endif
@foreach($doc['authorisations'] as $auth)
<div class="text"><h3>Authorisation{{ isset($auth['customer']) ? ' - ' . $auth['customer'] : '' }}</h3>
    <div>{{ implode(' · ', array_filter([$auth['number'] ? 'No. ' . $auth['number'] : null, $auth['currency'] . ' ' . $money($auth['amount']), $auth['by'], $auth['on']->format('d M Y')])) }}</div></div>
@endforeach

@if($doc['scope_of_work'])
<div class="text"><h3>Scope of work</h3><div>{{ $doc['scope_of_work'] }}</div></div>
@endif
@if($doc['terms'])
<div class="text"><h3>Terms and conditions</h3><div>{{ $doc['terms'] }}</div></div>
@endif
@if($doc['prepared_by'])
<div class="text muted">Prepared by {{ $doc['prepared_by'] }}</div>
@endif
</body>
</html>
