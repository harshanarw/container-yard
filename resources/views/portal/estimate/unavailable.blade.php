@extends('portal.layout')

{{-- The customer's link to an estimate that is still a draft: new, or being
     revised. Nothing on it is shown until it is sent. --}}

@section('title', 'Estimate ' . $estimate->estimate_no)

@section('content')
<div class="text-center py-5">
  <i class="bi bi-hourglass-split text-primary" style="font-size:2.5rem;"></i>
  <h5 class="fw-bold mt-3">Estimate {{ $estimate->estimate_no }} is not ready yet</h5>
  <p class="text-muted mb-0">
    {{ $estimate->version_no > 1
        ? 'We are revising this estimate. The new version will appear here when we send it.'
        : 'This estimate is being prepared. It will appear here when we send it.' }}
  </p>
</div>
@endsection
