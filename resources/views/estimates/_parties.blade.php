{{-- Who decides and pays for what: one block for each party on the estimate
     (EstimateController::partyCards). Each customer has their own link and
     sees only their own part. $parties, $estimate, $single. --}}
@php
    $money = fn ($v) => number_format((float) $v, 2);
    $open  = in_array($estimate->status, \App\Models\Estimate::WITH_CUSTOMER_STATUSES, true);
@endphp
<div class="card content-card mb-3">
    <div class="card-header"><i class="bi bi-people me-2 text-primary"></i>{{ $single ? 'Customer Link' : 'Parties' }}</div>
    <div class="list-group list-group-flush">
        @foreach($parties as $party)
        @php
            $doc = $party['doc'];
            $token = $party['token'];
            $auth = $party['authorisation'];
        @endphp
        <div class="list-group-item py-3 small party-block" data-party="{{ $party['key'] }}">
            <div class="d-flex justify-content-between align-items-start gap-2">
                <div>
                    <div class="fw-semibold">{{ $party['name'] }}</div>
                    <div class="text-muted">
                        @foreach($doc['parties'] as $p)<span class="badge bg-light text-dark border" title="{{ $p['name'] }}">{{ $p['code'] }}</span> @endforeach
                        {{ count($doc['lines']) }} {{ Str::plural('line', count($doc['lines'])) }}
                    </div>
                </div>
                <div class="text-end text-nowrap">
                    <div class="fw-semibold">{{ $doc['currency'] }} {{ $money($doc['totals']['grand_total']) }}</div>
                    @if($estimate->status !== 'draft')
                    <span class="badge bg-{{ $doc['status_colour'] }}">{{ str_replace('Awaiting your decision', 'Waiting', $doc['status_label']) }}</span>
                    @endif
                </div>
            </div>

            @if($auth)
            <form method="POST" action="{{ route('estimates.authorisation', [$estimate, $auth]) }}" class="bg-light rounded p-2 mt-2">
                @csrf @method('PATCH')
                <div class="d-flex justify-content-between mb-1">
                    <span class="fw-semibold">Authorised</span>
                    <span class="fw-semibold">{{ $auth->currency }} {{ $money($auth->amount) }}</span>
                </div>
                @can('estimates.approve')
                <div class="row g-1">
                    <div class="col-12"><input type="text" name="number" class="form-control form-control-sm" maxlength="35" value="{{ $auth->number }}" placeholder="Authorisation or PO number" aria-label="Authorisation number"></div>
                    <div class="col-7"><input type="text" name="authorised_by" class="form-control form-control-sm" maxlength="150" value="{{ $auth->authorised_by }}" placeholder="Authorised by" aria-label="Authorised by"></div>
                    <div class="col-5"><input type="date" name="authorised_on" class="form-control form-control-sm" value="{{ $auth->authorised_on->toDateString() }}" required aria-label="Authorised on"></div>
                    <div class="col-12"><button type="submit" class="btn btn-outline-secondary btn-sm">Save authorisation</button></div>
                </div>
                @else
                <div class="text-muted">{{ implode(' · ', array_filter([$auth->number, $auth->authorised_by, $auth->authorised_on->format('d M Y')])) }}</div>
                @endcan
            </form>
            @endif

            @can('estimates.approve')
            @if(! $single && $party['pending'] > 0)
            <div class="d-flex gap-2 mt-2">
                @foreach(['approve' => ['Approve', 'success'], 'reject' => ['Reject', 'danger']] as $action => [$label, $colour])
                <button type="button" class="btn btn-sm btn-outline-{{ $colour }} flex-grow-1" data-bs-toggle="modal" data-bs-target="#partyDecideModal"
                        data-kind="{{ $action }}" data-party="{{ $party['key'] }}" data-name="{{ $party['name'] }}" data-pending="{{ $party['pending'] }}">
                    {{ $label }}
                </button>
                @endforeach
            </div>
            @endif
            @endcan

            @if($party['key'] === \App\Models\Estimate::YARD)
            <div class="text-muted mt-2">No customer sees these lines or is billed for them.
                @if($open && $party['pending'] > 0) They need approval from the yard. @endif
            </div>
            @elseif($token)
            <div class="input-group input-group-sm mt-2">
                <input type="text" class="form-control font-monospace portal-url" value="{{ url('/portal/estimate/' . $token->token) }}"
                       @if($loop->first) id="portalUrl" @endif readonly aria-label="Link for {{ $party['name'] }}">
                <button class="btn btn-outline-secondary" type="button" title="Copy the link"
                        onclick="navigator.clipboard.writeText(this.previousElementSibling.value); this.querySelector('i').className = 'bi bi-check';">
                    <i class="bi bi-clipboard"></i>
                </button>
            </div>
            <div class="text-muted mt-1">
                {{ $token->email ?: 'No e-mail address' }} ·
                @if($token->first_accessed_at) opened {{ $token->first_accessed_at->format('d M Y H:i') }} @else <span class="text-warning-emphasis">not opened yet</span> @endif
                @if($token->expires_at) · until {{ $token->expires_at->format('d M Y H:i') }} @endif
            </div>
            @if($estimate->status === 'draft')
            <div class="text-muted">Until the estimate is sent, the link only says it is not ready.</div>
            @endif
            @elseif($estimate->status !== 'cancelled')
            <div class="text-muted mt-2">No working link. Sending it again makes a new one.</div>
            @endif

            <div class="d-flex flex-wrap gap-2 mt-2">
                @if(! $single)
                <a href="{{ route('estimates.pdf', ['estimate' => $estimate, 'party' => $party['key']]) }}" target="_blank" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-file-pdf me-1"></i>{{ $party['key'] === \App\Models\Estimate::YARD ? 'PDF' : 'Their PDF' }}</a>
                @endif
                @can('estimates.edit')
                @if($token?->email && $party['pending'] > 0)
                <form method="POST" action="{{ route('estimates.send-reminder', $estimate) }}">
                    @csrf
                    <input type="hidden" name="party" value="{{ $party['key'] }}">
                    <button type="submit" class="btn btn-sm btn-outline-info"><i class="bi bi-bell me-1"></i>Send Reminder</button>
                </form>
                @endif
                @if($token)
                <form method="POST" action="{{ route('estimates.revoke-token', $estimate) }}">
                    @csrf @method('PATCH')
                    <input type="hidden" name="party" value="{{ $party['key'] }}">
                    <button type="submit" class="btn btn-outline-danger btn-sm"
                            data-confirm="Revoke the link for {{ $party['name'] }}? It stops working."
                            data-confirm-title="Revoke Link" data-confirm-class="btn-danger" data-confirm-label="Revoke">
                        <i class="bi bi-shield-x me-1"></i>Revoke link
                    </button>
                </form>
                @endif
                @endcan
            </div>
        </div>
        @endforeach
    </div>
    @if(! $single && $open)
    <div class="card-footer bg-white small text-muted">Each customer sees and decides only their own lines. Repairs start once every party has decided.</div>
    @endif
</div>
