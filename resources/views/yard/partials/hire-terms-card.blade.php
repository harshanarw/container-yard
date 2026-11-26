{{--
    The Hire Terms card on a lease or rental detail screen (Rule 6.5 / 6.6):
    the terms, what has built up on them, and the form to enter or change them.

    @param  \Illuminate\Database\Eloquent\Model $agreement  LessorOnHire or ContainerHire (rateTiers loaded)
    @param  string  $party         "the lessor" / "the customer"
    @param  string  $action        PUT route for the terms
    @param  bool    $canEdit
    @param  string  $accrualLabel  what the accrued figure is, in words
    Also reads $currencies, $termsLock and $accrual from the page.
--}}
@php
    $hasTerms = $agreement->rateTiers->isNotEmpty();
    $openForm = $errors->has('tiers') || collect($errors->keys())->contains(fn ($k) => str_starts_with($k, 'tiers.') || in_array($k, ['hire_currency', 'partial_tier_rule'], true));
@endphp
<div class="card content-card mt-3" id="hireTermsCard">
    <div class="card-header py-2 d-flex justify-content-between align-items-center">
        <span class="fw-semibold small"><i class="bi bi-cash-coin me-2 text-primary"></i>Hire Terms <span class="text-muted fw-normal">· with {{ $party }}</span></span>
        @if($canEdit && ! $termsLock)
        <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#hireTermsForm">
            <i class="bi bi-pencil me-1"></i>{{ $hasTerms ? 'Change' : 'Add terms' }}
        </button>
        @endif
    </div>
    <div class="card-body small">
        @if($hasTerms)
            <div class="row g-2 mb-2">
                <div class="col-sm-4"><span class="text-muted d-block">Currency</span><span class="fw-semibold">{{ $agreement->hireCurrency() }}</span></div>
                <div class="col-sm-8"><span class="text-muted d-block">A part month is charged</span>{{ \App\Services\Billing\HireTierPricing::PARTIAL_RULES[$agreement->partial_tier_rule] ?? $agreement->partial_tier_rule }}</div>
            </div>
            <ol class="mb-2 ps-3">
                @foreach($agreement->rateTiers as $t)
                    <li>{{ $t->label() }}</li>
                @endforeach
            </ol>
        @else
            <div class="alert alert-warning py-2 mb-2" id="noHireTerms">
                <i class="bi bi-exclamation-triangle me-1"></i>No hire terms yet. Nothing can be priced or billed for this
                agreement until the rates agreed with {{ $party }} are entered.
            </div>
        @endif

        @if($accrual && $accrual['days'] > 0)
        <div class="p-2 rounded" style="background:#f8fafc;border:1px solid #e2e8f0;" id="hireAccrual">
            <div class="d-flex justify-content-between">
                <span class="text-muted">{{ $accrualLabel }} <span style="font-size:.72rem;">({{ $accrual['days'] }} day{{ $accrual['days'] === 1 ? '' : 's' }}@if($accrual['describe']): {{ $accrual['describe'] }}@endif)</span></span>
                <span class="font-monospace fw-semibold">{{ $accrual['currency'] }} {{ number_format($accrual['accrued'], 2) }}</span>
            </div>
            @if($accrual['currency'] !== $accrual['base'])
            <div class="d-flex justify-content-between text-muted" style="font-size:.75rem;">
                <span>In {{ $accrual['base'] }}@if($accrual['rate_found']) @ {{ number_format($accrual['rate'], 2) }}@endif</span>
                <span class="font-monospace">{{ $accrual['rate_found'] ? $accrual['base'] . ' ' . number_format($accrual['accrued_base'], 2) : 'no exchange rate' }}</span>
            </div>
            @endif
            @if($accrual['billed'] > 0)
            <div class="text-muted" style="font-size:.72rem;">{{ number_format($accrual['total'], 2) }} to date, {{ number_format($accrual['billed'], 2) }} already invoiced.</div>
            @endif
            @foreach($accrual['warnings'] as $w)
                @if($hasTerms || ! str_starts_with($w, 'No hire terms'))
                <div class="text-warning-emphasis" style="font-size:.72rem;"><i class="bi bi-exclamation-triangle me-1"></i>{{ $w }}</div>
                @endif
            @endforeach
        </div>
        @endif

        @if($termsLock)
        <div class="text-muted mt-2" style="font-size:.75rem;"><i class="bi bi-lock me-1"></i>{{ $termsLock }}</div>
        @endif

        @if($canEdit && ! $termsLock)
        <div class="collapse {{ $openForm ? 'show' : '' }} mt-3" id="hireTermsForm">
            <form method="POST" action="{{ $action }}">
                @csrf
                @method('PUT')
                @include('yard.partials.hire-terms-fields', ['agreement' => $agreement, 'party' => $party])
                <div class="mt-3">
                    <button type="submit" class="btn btn-primary btn-sm px-3"><i class="bi bi-check-circle me-1"></i>Save terms</button>
                </div>
            </form>
        </div>
        @endif
    </div>
</div>
