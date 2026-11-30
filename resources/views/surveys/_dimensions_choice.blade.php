{{-- "Dimensions required?" above the damage rows (App\Support\DamageSize).
     $required: the survey's choice, or the M&R Settings default on a new one.
     $locked: the survey has an estimate, so the choice stays as it is. --}}
<div class="d-flex flex-wrap align-items-center gap-2 px-3 py-2 border-bottom" id="dimensionsChoice">
    <span class="small fw-semibold">Dimensions required?</span>
    <div class="btn-group btn-group-sm" role="group" aria-label="Dimensions required">
        @foreach(['0' => 'No', '1' => 'Yes'] as $value => $label)
            <input type="radio" class="btn-check dimensions-required" name="dimensions_required" value="{{ $value }}"
                   id="dimensionsRequired{{ $value }}" autocomplete="off"
                   @checked((bool) $required === ($value === 1)) @disabled($locked)>
            <label class="btn btn-outline-primary px-3" for="dimensionsRequired{{ $value }}">{{ $label }}</label>
        @endforeach
    </div>
    <span class="small text-muted">
        @if($locked)
            <i class="bi bi-lock me-1"></i>Cannot be changed: this survey has an estimate.
        @else
            Yes: square-feet damages need a length and width in feet.
        @endif
    </span>
</div>
