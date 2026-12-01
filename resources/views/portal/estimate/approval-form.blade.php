<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Customer Decision Record - {{ $doc['estimate_no'] }}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: Arial, Helvetica, sans-serif; font-size: 12px; color: #222; background: #fff; }
  .page { max-width: 820px; margin: 0 auto; padding: 36px 40px; }

  /* Header */
  .header { display: flex; justify-content: space-between; align-items: flex-start;
            border-bottom: 3px solid #1a56db; padding-bottom: 14px; margin-bottom: 20px; }
  .company-name { font-size: 17px; font-weight: bold; color: #1a56db; }
  .company-sub  { font-size: 10px; color: #666; margin-top: 3px; }
  .doc-title    { text-align: right; }
  .doc-title h1 { font-size: 14px; font-weight: bold; text-transform: uppercase;
                  letter-spacing: .5px; color: #1a56db; }
  .doc-title .ref { font-size: 11px; color: #444; margin-top: 4px; }

  /* Info table */
  .info-table { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
  .info-table td { padding: 5px 10px; border: 1px solid #ddd; font-size: 11px; }
  .info-table td.lbl { background: #f4f6fb; font-weight: bold; color: #555; width: 22%; }
  .info-table td.val { font-weight: 600; }

  /* Decision summary pills */
  .summary-bar { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; padding: 10px 12px;
                 background: #f8f9fa; border: 1px solid #dee2e6; border-radius: 6px; }
  .pill { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px;
          border-radius: 20px; font-size: 10px; font-weight: 700; }
  .pill-approved  { background: #d1fae5; color: #065f46; }
  .pill-rejected  { background: #fee2e2; color: #991b1b; }
  .pill-amended   { background: #fef3c7; color: #92400e; }
  .pill-pending   { background: #e5e7eb; color: #374151; }

  /* Line items */
  .items-table { width: 100%; border-collapse: collapse; margin-bottom: 16px; font-size: 11px; }
  .items-table thead th { background: #1a56db; color: #fff; padding: 6px 8px; text-align: left; }
  .items-table thead th.r { text-align: right; }
  .items-table tbody td { padding: 5px 8px; border-bottom: 1px solid #eee; vertical-align: top; }
  .items-table tbody td.r { text-align: right; }

  /* Row status colours */
  .row-approved  { background: #f0fdf4; }
  .row-rejected  { background: #fff5f5; }
  .row-amended   { background: #fffbeb; }
  .row-pending   { background: #f9fafb; }

  .strike { text-decoration: line-through; color: #9ca3af; }

  /* Decision badge in table */
  .badge { display: inline-block; padding: 2px 7px; border-radius: 10px;
           font-size: 10px; font-weight: 700; white-space: nowrap; }
  .badge-approved { background: #d1fae5; color: #065f46; }
  .badge-rejected { background: #fee2e2; color: #991b1b; }
  .badge-amended  { background: #fef3c7; color: #92400e; }
  .badge-pending  { background: #e5e7eb; color: #374151; }

  .line-note { font-size: 9.5px; color: #6b7280; font-style: italic; margin-top: 3px; }

  /* Footer totals */
  .items-table tfoot td { padding: 5px 8px; font-size: 11px; }
  .items-table tfoot tr.subtotal-row td { color: #555; }
  .items-table tfoot tr.rejected-row td { color: #b91c1c; font-style: italic; }
  .items-table tfoot tr.amended-row td  { color: #92400e; font-style: italic; }
  .items-table tfoot tr.agreed-row td  { font-weight: bold; font-size: 12px;
            background: #d1fae5; border-top: 2px solid #059669; color: #065f46; }
  .items-table tfoot tr.pending-row td { color: #6b7280; font-style: italic; }

  /* Pending warning */
  .pending-notice { border: 1px solid #f59e0b; border-radius: 4px; padding: 10px 14px;
                    background: #fffbeb; margin-bottom: 16px; font-size: 11px; color: #92400e; }

  /* Declaration */
  .declaration { border: 1px solid #bbb; border-radius: 4px; padding: 12px 14px;
                 margin-bottom: 22px; font-size: 11px; line-height: 1.7; background: #fffdf0; }
  .declaration strong.title { display: block; margin-bottom: 4px; font-size: 12px; }

  /* Signature block */
  .sig-block { border: 1px solid #ccc; border-radius: 4px; padding: 16px;
               margin-bottom: 20px; page-break-inside: avoid; }
  .sig-block h3 { font-size: 11px; text-transform: uppercase; letter-spacing: .5px;
                  color: #1a56db; margin-bottom: 12px; border-bottom: 1px solid #ddd; padding-bottom: 6px; }
  .sig-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
  .sig-field { margin-bottom: 14px; }
  .sig-field label { font-size: 10px; color: #666; text-transform: uppercase; letter-spacing: .4px;
                     display: block; margin-bottom: 4px; }
  .sig-line { border-bottom: 1px solid #333; height: 28px; width: 100%; position: relative; }
  .sig-line.prefilled { border-bottom: 1px solid #9ca3af; }
  .sig-prefill { position: absolute; bottom: 4px; left: 0; font-size: 11px;
                 font-weight: 600; color: #1e40af; }
  .sig-large { height: 60px; }

  /* Footer */
  .footer { margin-top: 24px; padding-top: 10px; border-top: 1px solid #ddd;
            display: flex; justify-content: space-between; font-size: 9px; color: #999; }

  /* Print */
  @media print {
    body { background: #fff; }
    .no-print { display: none !important; }
    .page { padding: 20px; }
  }
  .items-table tfoot td.r { text-align: right; }
  .actions { display: flex; justify-content: flex-end; gap: 8px; max-width: 820px; margin: 0 auto; padding: 14px 40px 0; }
  .actions a, .actions button { background: #1a56db; color: #fff; border: 0; border-radius: 6px; padding: 9px 18px;
                                font: bold 12px Arial, sans-serif; text-decoration: none; cursor: pointer; }
  .actions a { background: #5c636a; }
</style>
</head>
<body>

<div class="actions no-print">
  <a href="{{ $backUrl }}">Back to the estimate</a>
  <button type="button" onclick="window.print()">Print / Save PDF</button>
</div>

{{-- $doc is customer-safe (App\Services\EstimateDocument). --}}
@php
  $money   = fn ($v) => number_format((float) $v, 2);
  $cur     = $doc['currency'];
  $counts  = $doc['decisions']['counts'];
  $amounts = $doc['decisions']['amounts'];
  $agreed  = $doc['decisions']['approved'];
  $hasPending  = ($counts['pending'] ?? 0) > 0;
  $hasRejected = ($counts['rejected'] ?? 0) > 0;
  $hasAmended  = ($counts['amended'] ?? 0) > 0;
  $ref = $doc['estimate_no'] . ($doc['version_no'] > 1 ? ' version ' . $doc['version_no'] : '');
@endphp

<div class="page">

  {{-- Header --}}
  <div class="header">
    <div>
      <div class="company-name">{{ $company->company_name }}</div>
      @if(!empty($company->address))
        <div class="company-sub">{{ $company->address }}</div>
      @endif
    </div>
    <div class="doc-title">
      <h1>Repair Estimate<br>Customer Decision Record</h1>
      <div class="ref">Ref: {{ $ref }}</div>
      <div class="ref" style="color:#888;">{{ now()->format('d M Y') }}</div>
    </div>
  </div>

  @if($doc['notice'])
  <div class="pending-notice">{{ $doc['notice'] }}</div>
  @endif

  <table class="info-table">
    @foreach([
      ['Estimate No.', $ref, 'Estimate Date', $doc['estimate_date']->format('d M Y')],
      ['Container', $doc['container_no'] . ' (' . $doc['equipment'] . ')', 'Valid Until', $doc['valid_until']->format('d M Y')],
      ['Customer', $doc['customer'] ?? '-', 'Currency', $cur],
    ] as [$l1, $v1, $l2, $v2])
    <tr><td class="lbl">{{ $l1 }}</td><td class="val">{{ $v1 }}</td><td class="lbl">{{ $l2 }}</td><td class="val">{{ $v2 }}</td></tr>
    @endforeach
  </table>

  <div class="summary-bar">
    @foreach(['approved', 'rejected', 'amended', 'pending'] as $key)
      @if(($counts[$key] ?? 0) > 0)
      <span class="pill pill-{{ $key }}">{{ $counts[$key] }} {{ \App\Services\EstimateDocument::DECISIONS[$key][0] }}</span>
      @endif
    @endforeach
  </div>

  @if($hasPending)
  <div class="pending-notice">Some lines have no decision yet, so this record is not complete.</div>
  @endif

  <table class="items-table">
    <thead>
      <tr>
        <th style="width:4%">#</th>
        <th style="width:9%">Location</th>
        <th style="width:7%">Comp.</th>
        <th style="width:7%">Dam.</th>
        <th style="width:7%">Rep.</th>
        <th style="width:6%">Party</th>
        <th>Description</th>
        <th style="width:17%">Size</th>
        <th class="r" style="width:12%">Amount</th>
        <th style="width:15%">Decision</th>
      </tr>
    </thead>
    <tbody>
      @foreach($doc['lines'] as $line)
      @php $out = $line['decision'] === 'rejected' ? 'strike' : ''; @endphp
      <tr class="row-{{ $line['decision'] }}">
        <td>{{ $line['no'] }}</td>
        @foreach(['location', 'component', 'damage', 'repair'] as $key)
        <td class="{{ $out }}" style="font-family:monospace;">{{ $line[$key] ?? '-' }}</td>
        @endforeach
        <td class="{{ $out }}" style="font-family:monospace;">{{ $line['responsibility']['code'] ?? '-' }}</td>
        <td>
          <span class="{{ $out }}">{{ $line['description'] }}</span>
          @if($line['work'])<div class="line-note">{{ $line['work'] }}</div>@endif
          @if($line['decision_note'])<div class="line-note">Note: {{ $line['decision_note'] }}</div>@endif
        </td>
        <td class="{{ $out }}">{{ $line['size'] }}</td>
        <td class="r {{ $out }}">{{ $money($line['amount']) }}</td>
        <td><span class="badge badge-{{ $line['decision'] }}">{{ $line['decision_label'] }}</span></td>
      </tr>
      @endforeach
    </tbody>
    <tfoot>
      @foreach(array_filter(['Approved lines' => $agreed['subtotal'], 'SSCL' => $agreed['sscl'], 'VAT' => $agreed['vat'], 'Tax' => $agreed['other_tax']]) as $label => $value)
      <tr class="subtotal-row"><td colspan="8" style="text-align:right;">{{ $label }}</td><td class="r">{{ $money($value) }}</td><td></td></tr>
      @endforeach
      <tr class="agreed-row">
        <td colspan="8" style="text-align:right;">AGREED TOTAL (approved lines)</td>
        <td class="r" style="white-space:nowrap;">{{ $cur }} {{ $money($agreed['total']) }}</td><td></td>
      </tr>
      @foreach(['rejected' => 'Rejected (not included)', 'amended' => 'Change requested (not included)', 'pending' => 'Not decided (not included)'] as $key => $label)
        @if(($amounts[$key] ?? 0) > 0)
        <tr class="{{ $key }}-row"><td colspan="8" style="text-align:right;">{{ $label }}{{ $doc['taxable'] ? ', before tax' : '' }}</td><td class="r">{{ $money($amounts[$key]) }}</td><td></td></tr>
        @endif
      @endforeach
    </tfoot>
  </table>

  @foreach($doc['authorisations'] as $auth)
  <table class="info-table">
    <tr><td class="lbl">Authorisation No.</td><td class="val">{{ $auth['number'] ?? '' }}</td>
        <td class="lbl">Amount, with tax</td><td class="val">{{ $auth['currency'] }} {{ $money($auth['amount']) }}</td></tr>
    <tr><td class="lbl">Authorised by</td><td class="val">{{ $auth['by'] ?? '' }}</td>
        <td class="lbl">Date</td><td class="val">{{ $auth['on']->format('d M Y') }}</td></tr>
  </table>
  @endforeach

  {{-- Declaration --}}
  <div class="declaration">
    <strong class="title">Declaration</strong>
    I, the undersigned, being duly authorised on behalf of
    <strong>{{ $doc['customer'] ?? '____________________________' }}</strong>,
    hereby confirm that I have reviewed the repair estimate
    (Ref: <strong>{{ $ref }}</strong>) for container
    <strong>{{ $doc['container_no'] }}</strong>
    and that the decisions recorded above against each line item accurately reflect my authorised instructions.
    @if(!$hasRejected && !$hasAmended && !$hasPending)
      I approve all repair works as listed, with an agreed total of
      <strong>{{ $cur }} {{ $money($agreed['total']) }}</strong>.
    @else
      The agreed amount for approved line items is
      <strong>{{ $cur }} {{ $money($agreed['total']) }}</strong>.
      @if($hasRejected) Rejected line items are not authorised for repair. @endif
      @if($hasPending) Lines that are not decided are not authorised for repair. @endif
      @if($hasAmended) Lines marked as "Change requested" are subject to further discussion with the depot before work proceeds. @endif
    @endif
    I confirm I am authorised to make this decision on behalf of my organisation.
  </div>

  {{-- Signature Block --}}
  <div class="sig-block">
    <h3>Authorised Signatory</h3>
    <div class="sig-grid">
      <div>
        <div class="sig-field">
          <label>Full Name</label>
          <div class="sig-line{{ $latestApprover?->approver_name ? ' prefilled' : '' }}">
            @if($latestApprover?->approver_name)
              <span class="sig-prefill">{{ $latestApprover->approver_name }}</span>
            @endif
          </div>
        </div>
        <div class="sig-field">
          <label>Designation / Title</label>
          <div class="sig-line{{ $latestApprover?->approver_designation ? ' prefilled' : '' }}">
            @if($latestApprover?->approver_designation)
              <span class="sig-prefill">{{ $latestApprover->approver_designation }}</span>
            @endif
          </div>
        </div>
        <div class="sig-field">
          <label>Date</label>
          <div class="sig-line"></div>
        </div>
      </div>
      <div>
        <div class="sig-field">
          <label>Signature</label>
          <div class="sig-line" style="height:60px;"></div>
        </div>
        <div class="sig-field">
          <label>Company Stamp (if applicable)</label>
          <div class="sig-line" style="height:60px;"></div>
        </div>
      </div>
    </div>
  </div>

  {{-- Footer --}}
  <div class="footer">
    <span>{{ $company->company_name }}@if(!empty($company->email)) &nbsp;·&nbsp; {{ $company->email }}@endif</span>
    <span>Generated {{ now()->format('d M Y H:i') }} &nbsp;·&nbsp; {{ $ref }}</span>
  </div>
  <div style="text-align:center;font-size:8px;color:#aaa;margin-top:6px;">
    &copy; {{ date('Y') }} {{ $company->software_provider ?? 'CYM Software' }}
  </div>

</div>

<script>
  window.addEventListener('load', function () {
    setTimeout(function () { window.print(); }, 400);
  });
</script>

</body>
</html>
