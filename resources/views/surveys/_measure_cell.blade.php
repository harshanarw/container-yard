{{-- How a damage is measured; the figure itself goes in Qty (App\Support\MeasureUnit).
     $index: the damage row; $selected: the stored unit (null on a new row). --}}
@php $measureSel = ($selected ?? null) ?: \App\Support\MeasureUnit::PIECES; @endphp
<select name="damages[{{ $index }}][measure_unit]" class="form-select form-select-sm measure-unit"
        data-touched="{{ ($selected ?? null) ? '1' : '' }}" style="min-width:105px" title="How the damage is measured">
    @foreach(\App\Support\MeasureUnit::CHOICES as $code => $label)
        <option value="{{ $code }}" @selected($measureSel === $code)>{{ $label }}</option>
    @endforeach
</select>
