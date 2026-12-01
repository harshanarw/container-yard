@extends('portal.layout')

{{-- The customer's page for an estimate. $doc is customer-safe
     (App\Services\EstimateDocument): show nothing about the estimate that is
     not in it. One window is shared by every decision; the customer's name
     and position are remembered in their browser until the tab is closed. --}}

@section('title', 'Estimate ' . $doc['estimate_no'])

@push('head')
<style>
  .est-head { background: #1a56db; color: #fff; border-radius: 12px; padding: 22px 26px; }
  .est-head .no { font-size: 1.5rem; font-weight: 800; font-family: monospace; overflow-wrap: anywhere; }
  .est-head .total { font-size: 1.5rem; font-weight: 800; white-space: nowrap; }
  .est-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px 20px; }
  .est-facts dt { font-size: .75rem; font-weight: 400; opacity: .85; margin: 0; }
  .est-facts dd { font-weight: 600; margin: 0; overflow-wrap: anywhere; }

  .est-line { display: grid; grid-template-columns: minmax(0, 1fr) 250px; gap: 8px 24px; padding: 16px 20px; border-top: 1px solid #dee2e6; }
  .est-line:first-child { border-top: 0; }
  .est-code { font-family: monospace; font-weight: 700; font-size: .8rem; background: #eff6ff; color: #1e40af;
              border: 1px solid #bfdbfe; border-radius: 4px; padding: 1px 6px; }
  .est-costs { display: grid; grid-template-columns: 1fr auto; gap: 2px 12px; font-size: .85rem; align-content: start; }
  .est-costs .n { text-align: right; white-space: nowrap; }
  .est-costs .sum { font-weight: 700; border-top: 1px solid #dee2e6; padding-top: 3px; margin-top: 2px; font-size: .95rem; }
  .est-decide { grid-column: 1 / -1; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .est-decide .btn { min-height: 38px; }
  .est-totals { display: grid; grid-template-columns: 1fr auto; gap: 4px 20px; max-width: 340px; margin-left: auto; }
  .est-totals .n { text-align: right; white-space: nowrap; }
  .est-totals .grand { font-weight: 700; font-size: 1.1rem; color: #1a56db; border-top: 2px solid #1a56db; padding-top: 6px; }
  @media (max-width: 680px) {
    .est-head { padding: 18px 16px; }
    .est-line { grid-template-columns: minmax(0, 1fr); padding: 14px 16px; }
    .est-decide .btn { flex: 1 1 auto; }
  }
</style>
@endpush

@section('content')
@php
  $money  = fn ($v) => number_format((float) $v, 2);
  $plain  = fn ($v) => (string) (float) $v;
  $totals = $doc['totals'];
  $agreed = $doc['decisions']['approved'];
  $counts = $doc['decisions']['counts'];
  $left   = $counts['pending'] ?? 0;
  $decided = array_sum($counts) - $left;
@endphp

@if($doc['can_decide'] && $portalToken->expires_at)
<div class="alert alert-warning py-2 small mt-3">
  <i class="bi bi-clock me-1"></i>This link works until <strong>{{ \App\Services\EstimateDocument::moment($portalToken->expires_at) }}</strong>.
</div>
@elseif(! $doc['can_decide'])
<div class="alert alert-{{ $doc['status_colour'] }} py-2 small mt-3">
  <i class="bi bi-info-circle me-1"></i>Your decision on this estimate: <strong>{{ $doc['status_label'] }}</strong>.
  Please contact us if it needs to change.
</div>
@endif
@if($doc['notice'])
<div class="alert alert-secondary py-2 small mt-3">{{ $doc['notice'] }}</div>
@endif
@if($doc['can_decide'] && $doc['expired'])
<div class="alert alert-warning py-2 small">
  <i class="bi bi-exclamation-triangle me-1"></i>This estimate was valid until <strong>{{ $doc['valid_until']->format('d M Y') }}</strong>.
  Please check with us that the prices still apply.
</div>
@endif
@if($errors->any())
<div class="alert alert-danger py-2 small" role="alert">
  <strong>Your decision was not saved.</strong>
  @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
</div>
@endif

<div class="est-head mb-4 mt-2">
  <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap">
    <div>
      <div class="small">Repair Estimate{{ $doc['version_no'] > 1 ? ', version ' . $doc['version_no'] : '' }}
        <span class="badge bg-light text-dark ms-1">{{ $doc['status_label'] }}</span></div>
      <h1 class="no mb-0">{{ $doc['estimate_no'] }}</h1>
    </div>
    <div class="text-sm-end">
      <div class="small">Total{{ $totals['grand_total'] > $totals['subtotal'] ? ', with tax' : '' }}</div>
      <div class="total">{{ $doc['currency'] }} {{ $money($totals['grand_total']) }}</div>
    </div>
  </div>
  <dl class="est-facts mt-3 mb-0">
    @foreach(array_filter([
      'Container' => $doc['container_no'],
      'Size / type' => $doc['equipment'],
      'Customer' => $doc['customer'],
      'Estimate date' => $doc['estimate_date']->format('d M Y'),
      'Original date' => $doc['original_date']?->format('d M Y'),
      'Valid until' => $doc['valid_until']->format('d M Y'),
    ]) as $label => $value)
    <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
    @endforeach
  </dl>
  <div class="d-flex flex-wrap gap-2 mt-3">
    <a href="{{ route('portal.estimate.pdf', $token) }}" class="btn btn-sm btn-light" target="_blank"><i class="bi bi-file-pdf me-1"></i>PDF</a>
    @if($photoCount > 0)
    <a href="{{ route('portal.estimate.photos', $token) }}" class="btn btn-sm btn-light"><i class="bi bi-images me-1"></i>Survey photos ({{ $photoCount }})</a>
    @endif
  </div>
</div>

@if($doc['usd_rate'])
<div class="alert alert-info py-2 small">
  All amounts are in <strong>{{ $doc['currency'] }}</strong>, at 1 USD = {{ number_format($doc['usd_rate'], 4) }} {{ $doc['currency'] }}
  ({{ $doc['estimate_date']->format('d M Y') }}).
</div>
@endif

<div class="card shadow-sm mb-4">
  <div class="card-header bg-white d-flex flex-wrap justify-content-between gap-2">
    <h2 class="h6 fw-semibold mb-0 py-1">Repairs ({{ count($doc['lines']) }})</h2>
    @if($doc['can_decide'])
    <span class="small text-muted py-1">{{ $decided }} of {{ count($doc['lines']) }} decided</span>
    @endif
  </div>

  @foreach($doc['lines'] as $line)
  <div class="est-line" id="line-{{ $line['id'] }}">
    <div>
      <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
        <span class="text-muted small me-1">{{ $line['no'] }}</span>
        @foreach(['location', 'component', 'damage', 'repair'] as $key)
          @if($line[$key])<span class="est-code">{{ $line[$key] }}</span>@endif
        @endforeach
      </div>
      <div class="fw-semibold">{{ $line['description'] }}</div>
      @if($line['work'])<div class="small">{{ $line['work'] }}</div>@endif
      @if($line['location_label'])<div class="small text-muted">{{ $line['location_label'] }}</div>@endif
      @if($line['note'])<div class="small text-muted">{{ $line['note'] }}</div>@endif
      <div class="small mt-1">Size: <strong>{{ $line['size'] }}</strong>
        @if($line['responsibility'])<span class="text-muted ms-2">Responsible: {{ $line['responsibility']['name'] }} ({{ $line['responsibility']['code'] }})</span>@endif
      </div>
    </div>
    <div class="est-costs">
      @if($line['flat'])
        <span class="text-muted">Flat price</span><span class="n">{{ $money($line['material']) }}</span>
      @else
        @if($line['labour'] > 0)
        <span class="text-muted">Labour{{ $line['hours'] > 0 && $line['rate'] > 0 ? ' (' . $plain($line['hours']) . ' h × ' . $money($line['rate']) . ')' : '' }}</span>
        <span class="n">{{ $money($line['labour']) }}</span>
        @endif
        @if($line['material'] > 0)<span class="text-muted">Material</span><span class="n">{{ $money($line['material']) }}</span>@endif
      @endif
      @if($line['other'] > 0)<span class="text-muted">Other</span><span class="n">{{ $money($line['other']) }}</span>@endif
      <span class="sum">Amount</span><span class="n sum">{{ $doc['currency'] }} {{ $money($line['amount']) }}</span>
    </div>
    <div class="est-decide">
      @if($doc['can_decide'] && $line['decision'] === 'pending')
        @foreach(['approved' => ['Approve', 'success', 'check-lg'], 'rejected' => ['Reject', 'danger', 'x-lg'], 'amended' => ['Request a change', 'secondary', 'pencil']] as $action => [$label, $colour, $icon])
        <button type="button" class="btn btn-sm btn-outline-{{ $colour }}" data-bs-toggle="modal" data-bs-target="#decideModal"
                data-kind="{{ $action }}" data-url="{{ route('portal.estimate.line-action', [$token, $line['id']]) }}"
                data-about="{{ $line['no'] }}. {{ $line['description'] }}" data-amount="{{ $doc['currency'] }} {{ $money($line['amount']) }}"
                aria-label="{{ $label }}: line {{ $line['no'] }}, {{ $line['description'] }}">
          <i class="bi bi-{{ $icon }} me-1"></i>{{ $label }}
        </button>
        @endforeach
      @else
        <span class="badge bg-{{ $line['decision_colour'] }}">{{ $line['decision_label'] }}</span>
        @if($line['decision_note'])<span class="small text-muted">{{ $line['decision_note'] }}</span>@endif
      @endif
    </div>
  </div>
  @endforeach

  <div class="card-body border-top">
    <div class="est-totals small">
      @if($totals['labour'] > 0)
      <span class="text-muted">Labour{{ $totals['hours'] > 0 ? ' (' . $plain($totals['hours']) . ' h)' : '' }}</span><span class="n text-muted">{{ $money($totals['labour']) }}</span>
      <span class="text-muted">Material and flat prices</span><span class="n text-muted">{{ $money($totals['material']) }}</span>
      @if($totals['other'] > 0)<span class="text-muted">Other</span><span class="n text-muted">{{ $money($totals['other']) }}</span>@endif
      @endif
      <span>Subtotal</span><span class="n">{{ $money($totals['subtotal']) }}</span>
      @if($totals['sscl'] > 0)<span>SSCL</span><span class="n">{{ $money($totals['sscl']) }}</span>@endif
      @if($totals['vat'] > 0)<span>VAT</span><span class="n">{{ $money($totals['vat']) }}</span>@endif
      @if($totals['other_tax'] > 0)<span>Tax</span><span class="n">{{ $money($totals['other_tax']) }}</span>@endif
      <span class="grand">Total</span><span class="n grand">{{ $doc['currency'] }} {{ $money($totals['grand_total']) }}</span>
      @if($decided)
      <span class="text-success fw-semibold">Approved{{ $left ? ' so far' : '' }}{{ $agreed['total'] != $agreed['subtotal'] ? ', with tax' : '' }}</span>
      <span class="n text-success fw-semibold">{{ $doc['currency'] }} {{ $money($agreed['total']) }}</span>
      @endif
    </div>
  </div>
</div>

@if($doc['authorisations'])
<div class="alert alert-success small">
  @foreach($doc['authorisations'] as $auth)
  <div><strong>Authorised: {{ $auth['currency'] }} {{ $money($auth['amount']) }}</strong>
    · {{ implode(' · ', array_filter([$auth['number'] ? 'No. ' . $auth['number'] : null, $auth['by'], $auth['on']->format('d M Y')])) }}</div>
  @endforeach
</div>
@endif

@if($doc['can_decide'])
<div class="card shadow-sm mb-4">
  <div class="card-body">
    <h2 class="h6 fw-semibold">{{ $decided ? 'Decide the rest together' : 'Decide the whole estimate' }}</h2>
    <p class="small text-muted mb-3">
      Approving accepts every line not decided yet, and we repair those lines. Lines you rejected or asked to change are left out.
      Rejecting the estimate declines every line, including any you approved earlier.
    </p>
    <div class="d-flex flex-wrap gap-2">
      <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#decideModal"
              data-kind="approve-all" data-url="{{ route('portal.estimate.approve', $token) }}"
              data-about="{{ $decided ? 'The ' . $left . ' remaining ' . Str::plural('line', $left) : 'All ' . count($doc['lines']) . ' ' . Str::plural('line', count($doc['lines'])) }}"
              data-amount="{{ $doc['currency'] }} {{ $money($doc['decisions']['amounts']['pending'] ?? 0) }}{{ $doc['taxable'] ? ' before tax' : '' }}">
        <i class="bi bi-check-circle me-1"></i>{{ $decided ? 'Approve remaining lines' : 'Approve all lines' }}
      </button>
      <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#decideModal"
              data-kind="reject-all" data-url="{{ route('portal.estimate.reject', $token) }}"
              data-about="The whole estimate" data-amount="{{ $doc['currency'] }} {{ $money($totals['grand_total']) }}">
        <i class="bi bi-x-circle me-1"></i>Reject the estimate
      </button>
    </div>
  </div>
</div>
@endif

@if($doc['scope_of_work'] || $doc['terms'])
<div class="card shadow-sm mb-4">
  <div class="card-body small">
    @if($doc['scope_of_work'])
      <h2 class="h6 fw-semibold">Scope of work</h2>
      <p class="text-muted" style="white-space:pre-line">{{ $doc['scope_of_work'] }}</p>
    @endif
    @if($doc['terms'])
      <h2 class="h6 fw-semibold">Terms and conditions</h2>
      <p class="text-muted mb-0" style="white-space:pre-line">{{ $doc['terms'] }}</p>
    @endif
  </div>
</div>
@endif

<div class="card shadow-sm mb-4">
  <div class="card-body">
    <h2 class="h6 fw-semibold">Signed copy (optional)</h2>
    <p class="small text-muted">
      If your company needs a signed copy: make your decisions above, print the approval form, sign it, then upload a scan or photo.
      Uploading a form does not record your decisions.
    </p>
    @if($signedDoc)
    <p class="small mb-2">
      <i class="bi bi-file-earmark-check text-success me-1"></i>
      <a href="{{ route('portal.estimate.signed-doc.view', [$token, $signedDoc->id]) }}" target="_blank">{{ $signedDoc->original_name }}</a>,
      uploaded {{ \App\Services\EstimateDocument::moment($signedDoc->created_at) }}. A new upload replaces it.
    </p>
    @endif
    <a href="{{ route('portal.estimate.approval-form', $token) }}" target="_blank" class="btn btn-sm btn-outline-primary mb-3">
      <i class="bi bi-printer me-1"></i>Approval form
    </a>
    <form method="POST" action="{{ route('portal.estimate.upload-signed', $token) }}" enctype="multipart/form-data">
      @csrf
      <label class="form-label small fw-semibold" for="signedDocument">Signed copy (PDF, JPG or PNG, up to 10 MB)</label>
      <div class="d-flex flex-wrap gap-2">
        <input type="file" name="signed_document" id="signedDocument" class="form-control form-control-sm" style="flex:1 1 220px"
               accept=".pdf,.jpg,.jpeg,.png" required>
        <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-upload me-1"></i>Upload</button>
      </div>
    </form>
  </div>
</div>

@if($doc['can_decide'])
<div class="modal fade" id="decideModal" tabindex="-1" aria-labelledby="decideTitle">
  <div class="modal-dialog">
    <form method="POST" id="decideForm" class="modal-content">
      @csrf
      <input type="hidden" name="action" id="decideAction">
      <div class="modal-header">
        <h2 class="modal-title h6" id="decideTitle"></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="bg-light rounded p-2 mb-3 small d-flex justify-content-between gap-3">
          <strong id="decideAbout"></strong><span class="fw-semibold text-nowrap" id="decideAmount"></span>
        </div>
        <div class="row g-2 mb-2">
          <div class="col-sm-6">
            <label class="form-label small fw-semibold" for="approverName">Full name</label>
            <input type="text" name="approver_name" id="approverName" class="form-control form-control-sm" maxlength="150" autocomplete="name" required>
          </div>
          <div class="col-sm-6">
            <label class="form-label small fw-semibold" for="approverDesignation">Position</label>
            <input type="text" name="approver_designation" id="approverDesignation" class="form-control form-control-sm" maxlength="150" autocomplete="organization-title" required>
          </div>
        </div>
        <div class="mb-2" id="decideNumberWrap">
          <label class="form-label small fw-semibold" for="decideNumber">Your authorisation or PO number (optional)</label>
          <input type="text" name="authorisation_number" id="decideNumber" class="form-control form-control-sm" maxlength="35">
        </div>
        <label class="form-label small fw-semibold" for="decideNotes" id="decideNotesLabel"></label>
        <textarea name="notes" id="decideNotes" class="form-control form-control-sm" rows="3" maxlength="1000"></textarea>
        <div class="form-check mt-3">
          <input class="form-check-input" type="checkbox" id="decideConfirm" required>
          <label class="form-check-label small" for="decideConfirm">I am authorised to make this decision for my company.</label>
        </div>
        <p class="small text-muted mt-2 mb-0">We record your name, position, IP address and browser with the decision.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Close</button>
        <button type="submit" class="btn btn-sm" id="decideSubmit"></button>
      </div>
    </form>
  </div>
</div>
@endif
@endsection

@push('scripts')
<script>
(function () {
  const modal = document.getElementById('decideModal');
  if (!modal) return;
  const $ = id => document.getElementById(id);
  // kind: [title, button, colour, notes label, notes needed]
  const KINDS = {
    'approved':    ['Approve this line', 'Approve', 'btn-success', 'Notes (optional)', false],
    'rejected':    ['Reject this line', 'Reject', 'btn-danger', 'Reason (optional)', false],
    'amended':     ['Request a change to this line', 'Send request', 'btn-primary', 'What should change?', true],
    'approve-all': ['Approve', 'Approve', 'btn-success', 'Notes (optional)', false],
    'reject-all':  ['Reject the estimate', 'Reject the estimate', 'btn-danger', 'Reason', true],
  };
  const FIELDS = ['approverName', 'approverDesignation', 'decideNumber'];
  // Remembered for this estimate only: an authorisation number belongs to one.
  const KEY = 'estimate.' + @json($doc['estimate_no']) + '.';

  modal.addEventListener('show.bs.modal', e => {
    const data = e.relatedTarget.dataset;
    const [title, button, colour, label, needed] = KINDS[data.kind];
    $('decideForm').action = data.url;
    $('decideAction').value = data.kind;
    $('decideAction').disabled = data.kind.endsWith('-all');
    $('decideTitle').textContent = title;
    $('decideAbout').textContent = data.about;
    $('decideAmount').textContent = data.amount;
    const approving = data.kind.startsWith('approve');
    $('decideNumberWrap').classList.toggle('d-none', !approving);
    $('decideNumber').disabled = !approving;
    $('decideNotesLabel').textContent = label;
    $('decideNotes').required = needed;
    $('decideNotes').value = '';
    $('decideConfirm').checked = false;
    $('decideSubmit').disabled = false;
    $('decideSubmit').textContent = button;
    $('decideSubmit').className = 'btn btn-sm ' + colour;
    try { FIELDS.forEach(id => { if (!$(id).value) $(id).value = sessionStorage.getItem(KEY + id) || ''; }); } catch (_) {}
  });
  modal.addEventListener('shown.bs.modal', () => ($('approverName').value ? $('decideNotes') : $('approverName')).focus());

  $('decideForm').addEventListener('submit', () => {
    try { FIELDS.forEach(id => sessionStorage.setItem(KEY + id, $(id).value)); } catch (_) {}
    $('decideSubmit').disabled = true;   // one decision per press
  });
})();
</script>
@endpush
