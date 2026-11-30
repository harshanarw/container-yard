{{-- The No. and Size (with its unit) cells of one damage row (App\Support\DamageSize).
     The only markup for them: surveys/_measure_js renders this once with the
     index "__i__" for the rows the page adds.
     $index: the row; $dmg: the saved damage, or null on a new row. --}}
@php
    $sizeUnit = ($dmg->measure_unit ?? null) ?: \App\Support\MeasureUnit::PIECES;
    $sizePlain = fn ($v) => $v === null ? '' : (float) $v;
@endphp
<td>
    <input type="number" name="damages[{{ $index }}][repeats]" class="form-control form-control-sm damage-repeats"
           value="{{ $dmg->repeats ?? 1 }}" step="1" min="1" max="{{ \App\Support\DamageSize::MAX_REPEATS }}"
           title="How many damages of this kind and size">
</td>
<td>
    <div class="damage-size-unit">
    <input type="number" name="damages[{{ $index }}][size]" class="form-control form-control-sm damage-size"
           value="{{ $sizePlain($dmg->size ?? null) }}" step="{{ \App\Support\MeasureUnit::step($sizeUnit) }}" min="0"
           max="{{ \App\Support\DamageSize::MAX_SIZE }}">
    @include('surveys._measure_cell', ['index' => $index, 'selected' => $dmg->measure_unit ?? null])
    </div>
    <div class="damage-sides d-none">
        <input type="number" name="damages[{{ $index }}][dim_length]" class="form-control form-control-sm damage-length"
               value="{{ $sizePlain($dmg->dim_length ?? null) }}" step="0.01" min="0.01" max="{{ \App\Support\DamageSize::MAX_SIDE }}"
               placeholder="L ft" title="Length of one damage, in feet (6 inches = 0.5)">
        <span class="text-muted">×</span>
        <input type="number" name="damages[{{ $index }}][dim_width]" class="form-control form-control-sm damage-width"
               value="{{ $sizePlain($dmg->dim_width ?? null) }}" step="0.01" min="0.01" max="{{ \App\Support\DamageSize::MAX_SIDE }}"
               placeholder="W ft" title="Width of one damage, in feet (6 inches = 0.5)">
    </div>
    <div class="damage-total text-muted"></div>
</td>
