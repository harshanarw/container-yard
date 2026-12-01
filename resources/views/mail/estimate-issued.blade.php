<!DOCTYPE html>
<html lang="en">
{{-- The estimate e-mail. $doc is customer-safe (App\Services\EstimateDocument):
     show nothing about the estimate that is not in it. Tables and inline
     styles only, as mail programs need; lines stack so a phone can show them. --}}
@php
  $money  = fn ($v) => number_format((float) $v, 2);
  $plain  = fn ($v) => (string) (float) $v;
  $totals = $doc['totals'];
  $portalUrl = url('/portal/estimate/' . $portalToken->token);
  $version = $doc['version_no'] > 1 ? ' version ' . $doc['version_no'] : '';
@endphp
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Repair Estimate {{ $doc['estimate_no'] }}</title>
</head>
<body style="margin:0;padding:0;background:#f0f2f5;font-family:'Segoe UI',Arial,sans-serif;color:#212529;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f0f2f5;"><tr><td align="center" style="padding:20px 8px;">
<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;">

  <tr><td style="background:#1a56db;border-radius:8px 8px 0 0;padding:24px;text-align:center;color:#ffffff;">
    @if(!empty($company->logo_url))
    <img src="{{ $company->logo_url }}" alt="{{ $company->company_name }}" style="max-height:52px;max-width:200px;">
    @else
    <div style="font-size:18px;font-weight:bold;">{{ $company->company_name }}</div>
    @endif
    <div style="font-size:14px;margin-top:10px;">Repair Estimate{{ $version }}</div>
    <div style="font-size:22px;font-weight:bold;">{{ $doc['estimate_no'] }}</div>
  </td></tr>

  <tr><td style="padding:22px 20px 0;font-size:15px;line-height:1.6;">
    <p style="margin:0 0 10px;">Dear {{ $doc['contact'] ?: ($doc['customer'] ?: 'Customer') }},</p>
    @if($customMessage)
    <p style="margin:0;">{!! nl2br(e($customMessage)) !!}</p>
    @else
    <p style="margin:0;">Please review {{ $doc['version_no'] > 1 ? 'the new version of our' : 'our' }} repair estimate for container <strong>{{ $doc['container_no'] }}</strong>.{{ $doc['version_no'] > 1 ? ' It replaces the earlier version.' : '' }}</p>
    @endif
  </td></tr>

  <tr><td style="padding:18px 20px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #dee2e6;border-collapse:collapse;font-size:14px;">
      @foreach([
        'Container' => $doc['container_no'] . ' (' . $doc['equipment'] . ')',
        'Estimate date' => $doc['estimate_date']->format('d M Y'),
        'Valid until' => $doc['valid_until']->format('d M Y'),
      ] as $label => $value)
      <tr>
        <td style="padding:8px 12px;border-bottom:1px solid #dee2e6;color:#5c636a;">{{ $label }}</td>
        <td style="padding:8px 12px;border-bottom:1px solid #dee2e6;text-align:right;font-weight:bold;">{{ $value }}</td>
      </tr>
      @endforeach
      <tr>
        <td style="padding:10px 12px;background:#eff6ff;font-weight:bold;">Total{{ $totals['grand_total'] > $totals['subtotal'] ? ', with tax' : '' }}</td>
        <td style="padding:10px 12px;background:#eff6ff;text-align:right;font-size:17px;font-weight:bold;color:#1a56db;white-space:nowrap;">{{ $doc['currency'] }} {{ $money($totals['grand_total']) }}</td>
      </tr>
    </table>
  </td></tr>

  {{-- A table cell for a button: the one way Outlook keeps its colour. --}}
  <tr><td align="center" style="padding:22px 20px 0;">
    <table role="presentation" cellpadding="0" cellspacing="0"><tr>
      <td style="background:#15803d;border-radius:6px;">
        <a href="{{ $portalUrl }}" style="display:inline-block;padding:13px 30px;color:#ffffff;font-size:16px;font-weight:bold;text-decoration:none;">Review and decide</a>
      </td>
    </tr></table>
    @if($portalToken->expires_at)
    <div style="font-size:13px;color:#5c636a;padding-top:8px;">This link works until {{ \App\Services\EstimateDocument::moment($portalToken->expires_at) }}.</div>
    @endif
    @if($pdfAttached)
    <div style="font-size:13px;color:#5c636a;padding-top:4px;">The estimate is also attached as a PDF.</div>
    @endif
    @if($photoCount > 0)
    <div style="font-size:14px;padding-top:8px;"><a href="{{ $portalUrl }}/photos" style="color:#1a56db;">See the survey photos ({{ $photoCount }})</a></div>
    @endif
  </td></tr>

  <tr><td style="padding:24px 20px 0;">
    <div style="font-size:15px;font-weight:bold;padding-bottom:6px;">Repairs ({{ count($doc['lines']) }})</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px;">
      @foreach($doc['lines'] as $line)
      <tr>
        <td style="padding:10px 8px 10px 0;border-top:1px solid #dee2e6;vertical-align:top;">
          <div style="font-family:Consolas,monospace;font-size:13px;font-weight:bold;color:#1e40af;">{{ implode(' / ', array_filter([$line['location'], $line['component'], $line['damage'], $line['repair']])) }}{{ $line['responsibility'] ? ' · Party ' . $line['responsibility']['code'] : '' }}</div>
          <div style="font-weight:bold;">{{ $line['no'] }}. {{ $line['description'] }}</div>
          @if($line['work'])<div style="font-size:13px;">{{ $line['work'] }}</div>@endif
          @if($line['note'])<div style="font-size:13px;color:#5c636a;">{{ $line['note'] }}</div>@endif
          <div style="font-size:13px;color:#5c636a;">
            {{ implode(' · ', array_filter([
              $line['size'],
              $line['flat'] ? 'flat price' : null,
              ! $line['flat'] && $line['labour'] > 0 ? 'labour ' . $money($line['labour']) . ($line['hours'] > 0 ? ' (' . $plain($line['hours']) . ' h)' : '') : null,
              ! $line['flat'] && $line['material'] > 0 ? 'material ' . $money($line['material']) : null,
              $line['other'] > 0 ? 'other ' . $money($line['other']) : null,
            ])) }}
          </div>
        </td>
        <td style="padding:10px 0;border-top:1px solid #dee2e6;vertical-align:top;text-align:right;font-weight:bold;white-space:nowrap;">{{ $money($line['amount']) }}</td>
      </tr>
      @endforeach
      @foreach(array_filter([
        'Subtotal' => $totals['subtotal'], 'SSCL' => $totals['sscl'], 'VAT' => $totals['vat'], 'Tax' => $totals['other_tax'],
      ], fn ($v, $k) => $k === 'Subtotal' || $v > 0, ARRAY_FILTER_USE_BOTH) as $label => $value)
      <tr>
        <td style="padding:5px 8px 5px 0;{{ $loop->first ? 'border-top:1px solid #dee2e6;' : '' }}text-align:right;color:#5c636a;">{{ $label }}</td>
        <td style="padding:5px 0;{{ $loop->first ? 'border-top:1px solid #dee2e6;' : '' }}text-align:right;white-space:nowrap;">{{ $money($value) }}</td>
      </tr>
      @endforeach
      <tr>
        <td style="padding:9px 8px 9px 0;border-top:2px solid #1a56db;text-align:right;font-weight:bold;">Total</td>
        <td style="padding:9px 0;border-top:2px solid #1a56db;text-align:right;font-weight:bold;white-space:nowrap;">{{ $doc['currency'] }} {{ $money($totals['grand_total']) }}</td>
      </tr>
    </table>
    @if($doc['usd_rate'])
    <div style="font-size:13px;color:#5c636a;">At 1 USD = {{ number_format($doc['usd_rate'], 4) }} {{ $doc['currency'] }}.</div>
    @endif
  </td></tr>

  <tr><td style="padding:22px 20px;font-size:13px;color:#5c636a;">
    If the button does not work, copy this link into your browser:<br>
    <a href="{{ $portalUrl }}" style="color:#1a56db;word-break:break-all;">{{ $portalUrl }}</a>
  </td></tr>

  <tr><td style="background:#f8f9fa;border-radius:0 0 8px 8px;padding:18px 20px;text-align:center;font-size:13px;color:#5c636a;">
    <strong>{{ $company->company_name }}</strong>
    @if(!empty($company->address))<br>{{ $company->address }}@endif
    @if(!empty($company->email))<br>{{ $company->email }}@endif
    <br><br>This e-mail was sent automatically. Please do not reply to it.
    <br>&copy; {{ date('Y') }} {{ $company->software_provider ?? 'CYM Software' }}
  </td></tr>
</table>
</td></tr></table>
</body>
</html>
