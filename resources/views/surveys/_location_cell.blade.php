{{-- One damage row's ISO 9897 location (RB23): typed, or picked on the box
     (surveys/_location_js, App\Support\CedexLocation). $index, $value. --}}
<div class="cedex-loc">
    <div class="input-group input-group-sm flex-nowrap">
        <input type="text" name="damages[{{ $index }}][location_cedex]" value="{{ $value }}"
               class="form-control form-control-sm font-monospace text-uppercase cedex-loc-input"
               maxlength="4" placeholder="RB23" autocomplete="off" style="width:64px;">
        <button type="button" class="btn btn-outline-secondary cedex-loc-btn" title="Pick the location on the box"><i class="bi bi-grid-3x3-gap"></i></button>
    </div>
    <div class="cedex-loc-desc text-muted" style="font-size:.66rem;line-height:1.2;max-width:150px;"></div>
</div>
