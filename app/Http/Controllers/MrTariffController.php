<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\MrCode;
use App\Models\MrTariffCustomerRate;
use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Models\MrTariffSlab;
use App\Services\MrTariffMatcher;
use App\Services\TariffRateCalculator;
use App\Support\CedexLocation;
use App\Support\MeasureUnit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class MrTariffController extends Controller
{
    public function __construct()
    {
        $this->middleware('can:masters.mr-tariff.view')->only(['index', 'show', 'itemSearch', 'rateLookup']);
        $this->middleware('can:masters.mr-tariff.create')->only(['store', 'storeItem', 'storeSlab']);
        $this->middleware('can:masters.mr-tariff.edit')->only(['update', 'toggleActive', 'updateItem', 'updateSlab', 'storeCustomerRate', 'destroyCustomerRate']);
        $this->middleware('can:masters.mr-tariff.delete')->only(['destroy', 'destroyItem', 'destroySlab']);
    }

    // ── Index ────────────────────────────────────────────────────────────────

    public function index()
    {
        $tariffs   = MrTariffHeader::with(['customer', 'createdBy', 'updatedBy'])
            ->withCount('items')
            ->orderByDesc('valid_from')
            ->get();

        $customers = Customer::selectable()->where('status', 'active')->orderBy('name')->get();

        return view('masters.mr-tariff.index', compact('tariffs', 'customers'));
    }

    // ── Store header ─────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $data = $request->validate([
            'customer_id'      => 'nullable|exists:customers,id',
            'name'             => 'required|string|max:100',
            'valid_from'       => 'required|date',
            'valid_to'         => 'nullable|date|after_or_equal:valid_from',
            'currency'         => 'required|string|size:3',
            'labour_rate'      => 'nullable|numeric|gt:0|max:99999.99',
            'charge_full_block' => 'nullable|boolean',
            'applicable_sizes' => 'nullable|array',
            'applicable_sizes.*' => 'in:20,40,45',
            'notes'            => 'nullable|string|max:500',
        ]);

        $data['charge_full_block'] = $request->boolean('charge_full_block', true);
        $data['applicable_sizes']  = $data['applicable_sizes'] ?? null;
        $data['is_active']  = true;
        $data['created_by'] = Auth::id();
        $data['updated_by'] = Auth::id();

        $tariff = MrTariffHeader::create($data);

        return redirect()
            ->route('masters.mr-tariff.show', $tariff)
            ->with('success', "M&R tariff \"{$tariff->name}\" created. Now add its items below.");
    }

    // ── Show ─────────────────────────────────────────────────────────────────

    public function show(MrTariffHeader $mrTariff)
    {
        $mrTariff->load(['customer', 'items.slabs', 'items.componentCode', 'items.repairCode', 'items.damageCode']);

        $codes = MrCode::whereIn('type', ['component', 'damage', 'repair'])->active()
            ->orderBy('code')->get(['id', 'type', 'code', 'name'])->groupBy('type');

        return view('masters.mr-tariff.show', [
            'mrTariff'       => $mrTariff,
            'codes'          => $codes,
            'customers'      => Customer::selectable()->where('status', 'active')->orderBy('name')->get(),
            'customerRates'  => MrTariffCustomerRate::with('customer')->where('rate_code', MrTariffCustomerRate::LABOUR)->get()
                ->sortBy(fn ($r) => $r->customer?->name),
            'operationTypes' => MrTariffItem::OPERATION_TYPES,
            'unitTypes'      => MrTariffItem::UNIT_TYPES,
        ]);
    }

    // ── Customer labour rates (used on the general tariff) ────────────────────

    public function storeCustomerRate(Request $request)
    {
        $data = $request->validate([
            'rate_customer_id' => 'required|exists:customers,id',
            'rate_per_hour'    => 'required|numeric|gt:0|max:99999.99',
        ]);

        MrTariffCustomerRate::updateOrCreate(
            ['customer_id' => $data['rate_customer_id'], 'rate_code' => MrTariffCustomerRate::LABOUR],
            ['rate_per_hour' => $data['rate_per_hour']]
        );

        return back()->with('success', 'Customer labour rate saved. Estimates already made keep their rate.');
    }

    public function destroyCustomerRate(MrTariffCustomerRate $customerRate)
    {
        $customerRate->delete();

        return back()->with('success', 'Customer labour rate removed. The tariff\'s own rate applies.');
    }

    // ── Update header ─────────────────────────────────────────────────────────

    public function update(Request $request, MrTariffHeader $mrTariff)
    {
        $data = $request->validate([
            'customer_id'      => 'nullable|exists:customers,id',
            'name'             => 'required|string|max:100',
            'valid_from'       => 'required|date',
            'valid_to'         => 'nullable|date|after_or_equal:valid_from',
            'currency'         => 'required|string|size:3',
            'labour_rate'      => 'nullable|numeric|gt:0|max:99999.99',
            'charge_full_block' => 'nullable|boolean',
            'applicable_sizes' => 'nullable|array',
            'applicable_sizes.*' => 'in:20,40,45',
            'notes'            => 'nullable|string|max:500',
        ]);

        $data['charge_full_block'] = $request->boolean('charge_full_block');
        // A default rate stops being one when it is changed or confirmed.
        $data['labour_rate_is_default'] = $mrTariff->labour_rate_is_default && ! $request->boolean('confirm_labour_rate')
            && isset($data['labour_rate']) && (float) $data['labour_rate'] === (float) $mrTariff->labour_rate;
        $data['applicable_sizes']  = $data['applicable_sizes'] ?? null;
        $data['updated_by'] = Auth::id();
        $mrTariff->update($data);

        return back()->with('success', "Tariff \"{$mrTariff->name}\" updated.");
    }

    // ── Toggle active ─────────────────────────────────────────────────────────

    public function toggleActive(MrTariffHeader $mrTariff)
    {
        $mrTariff->update(['is_active' => !$mrTariff->is_active, 'updated_by' => Auth::id()]);
        $state = $mrTariff->is_active ? 'activated' : 'deactivated';

        return back()->with('success', "Tariff \"{$mrTariff->name}\" {$state}.");
    }

    // ── Destroy header ────────────────────────────────────────────────────────

    public function destroy(MrTariffHeader $mrTariff)
    {
        $name = $mrTariff->name;
        $mrTariff->delete();   // its items and prices cascade

        return redirect()
            ->route('masters.mr-tariff.index')
            ->with('success', "M&R tariff \"{$name}\" deleted.");
    }

    // ── Store tariff item ─────────────────────────────────────────────────────

    public function storeItem(Request $request, MrTariffHeader $mrTariff)
    {
        $data = $this->itemData($request, $mrTariff);
        $data['mr_tariff_header_id'] = $mrTariff->id;
        $data['sort_order'] = MrTariffItem::where('mr_tariff_header_id', $mrTariff->id)->max('sort_order') + 1;
        MrTariffItem::create($data);
        return back()->with('success', 'Tariff item added.');
    }

    // ── Update tariff item ────────────────────────────────────────────────────

    public function updateItem(Request $request, MrTariffHeader $mrTariff, MrTariffItem $item)
    {
        abort_if($item->mr_tariff_header_id !== $mrTariff->id, 403);
        $data = $this->itemData($request, $mrTariff, $item);
        $data['is_active'] = $request->boolean('is_active');
        $item->fill($data);
        if ($request->boolean('confirm_price') || $item->isDirty(['flat_price', 'planned_hours', 'unit_type'])) {
            $item->is_default_price = false;
        }
        $item->save();
        return back()->with('success', 'Tariff item updated.');
    }

    /** Checked the same way when adding and editing. */
    private function itemData(Request $request, MrTariffHeader $mrTariff, ?MrTariffItem $item = null): array
    {
        $request->merge([
            'location_faces' => implode(',', MrTariffItem::codeList($request->input('location_faces'))) ?: null,
            'location_rows'  => implode(',', MrTariffItem::codeList($request->input('location_rows'))) ?: null,
            'box_types'      => implode(',', MrTariffItem::codeList($request->input('box_types'))) ?: null,
        ]);
        $letters = fn (array $allowed) => function ($attribute, $value, $fail) use ($allowed) {
            if ($wrong = array_diff(MrTariffItem::codeList($value), $allowed)) {
                $fail(implode(', ', $wrong) . ' is not one of ' . implode(' ', $allowed) . '.');
            }
        };
        $code = fn (string $type) => ['nullable', Rule::exists('mr_codes', 'id')->where('type', $type)];

        $data = $request->validate([
            'tariff_code'       => ['nullable', 'string', 'max:20',
                Rule::unique('mr_tariff_items')->where('mr_tariff_header_id', $mrTariff->id)->ignore($item)],
            'operation_type'    => ['required', Rule::in(MrTariffItem::OPERATION_TYPES)],
            'description'       => ['required', 'string', 'max:150'],
            'component_code_id' => $code('component'),
            'repair_code_id'    => $code('repair'),
            'damage_code_id'    => $code('damage'),
            'box_types'         => ['nullable', 'string', 'max:30'],
            'box_size'          => ['nullable', Rule::in(['20', '40', '45'])],
            'location_faces'    => ['nullable', 'string', 'max:20', $letters(array_keys(CedexLocation::FACES))],
            'location_rows'     => ['nullable', 'string', 'max:10',
                $letters(array_values(array_unique(array_merge(array_keys(CedexLocation::SIDE_ROWS), array_keys(CedexLocation::PLAN_ROWS)))))],
            'unit_type'         => ['required', Rule::in(MrTariffItem::UNIT_TYPES)],
            'flat_price'        => ['nullable', 'numeric', 'min:0', 'max:9999999.99'],
            'planned_hours'     => ['nullable', 'numeric', 'min:0', 'max:9999.99'],
            'notes'             => ['nullable', 'string', 'max:500'],
        ]);
        if (! isset($data['flat_price'])) {
            $data['planned_hours'] = null;   // hours come from the sizes
        }

        return $data;
    }

    /** One size per quantity and one "each additional", each with a quantity. */
    private function slabData(Request $request, MrTariffItem $item, ?MrTariffSlab $slab = null): array
    {
        $extra = $request->boolean('is_additional');
        $data = $request->validate([
            'qty_from'      => ['required', 'numeric', 'gt:0', 'max:999999',
                function ($attribute, $value, $fail) use ($item, $slab, $extra) {
                    $others = $item->slabs()->where('is_additional', $extra)->when($slab, fn ($q) => $q->whereKeyNot($slab->id));
                    if ($extra && $others->exists()) {
                        $fail('This item already has an "each additional" price.');
                    } elseif (! $extra && $others->where('qty_from', round((float) $value, 3))->exists()) {
                        $fail('This size already has a price.');
                    }
                }],
            'is_additional' => ['nullable', 'boolean'],
            'labor_hours'   => ['required', 'numeric', 'min:0', 'max:9999'],
            'material_cost' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);
        $size = MeasureUnit::format($data['qty_from'], $item->unit_type);

        return ['is_additional' => $extra, 'slab_label' => $extra ? "Each additional {$size}" : $size] + $data;
    }

    // ── Destroy tariff item ───────────────────────────────────────────────────

    public function destroyItem(MrTariffHeader $mrTariff, MrTariffItem $item)
    {
        abort_if($item->mr_tariff_header_id !== $mrTariff->id, 403);
        $item->delete();
        return back()->with('success', 'Tariff item deleted.');
    }

    // ── Store slab ────────────────────────────────────────────────────────────

    public function storeSlab(Request $request, MrTariffHeader $mrTariff, MrTariffItem $item)
    {
        abort_if($item->mr_tariff_header_id !== $mrTariff->id, 403);
        $data = $this->slabData($request, $item);
        $data['mr_tariff_item_id'] = $item->id;
        $data['sort_order'] = MrTariffSlab::where('mr_tariff_item_id', $item->id)->max('sort_order') + 1;
        MrTariffSlab::create($data);
        $item->update(['is_default_price' => false]);
        return back()->with('success', 'Price added.');
    }

    // ── Update slab ───────────────────────────────────────────────────────────

    public function updateSlab(Request $request, MrTariffHeader $mrTariff, MrTariffItem $item, MrTariffSlab $slab)
    {
        abort_if($item->mr_tariff_header_id !== $mrTariff->id, 403);
        abort_if($slab->mr_tariff_item_id !== $item->id, 403);
        $data = $this->slabData($request, $item, $slab);
        $slab->fill($data);
        if ($slab->isDirty(['qty_from', 'labor_hours', 'material_cost'])) {
            $item->update(['is_default_price' => false]);
        }
        $slab->save();
        return back()->with('success', 'Price updated.');
    }

    // ── Destroy slab ──────────────────────────────────────────────────────────

    public function destroySlab(MrTariffHeader $mrTariff, MrTariffItem $item, MrTariffSlab $slab)
    {
        abort_if($item->mr_tariff_header_id !== $mrTariff->id, 403);
        abort_if($slab->mr_tariff_item_id !== $item->id, 403);
        $slab->delete();
        $item->update(['is_default_price' => false]);
        return back()->with('success', 'Price deleted.');
    }

    // ── AJAX: item search for the estimate's Get Rate ─────────────────────────

    public function itemSearch(Request $request, MrTariffMatcher $matcher)
    {
        $customerId = $request->integer('customer_id') ?: null;
        $header = $matcher->header($customerId);
        $search = mb_strtolower(trim((string) $request->q));

        $items = ($header?->items ?? collect())
            ->when($search !== '', fn ($c) => $c->filter(fn ($i) => str_contains(mb_strtolower("{$i->tariff_code} {$i->description}"), $search)))
            ->when($request->filled('operation_type'), fn ($c) => $c->where('operation_type', $request->operation_type))
            ->when($request->filled('unit_type'), fn ($c) => $c->where('unit_type', $request->unit_type));

        return response()->json([
            'labour_rate' => $matcher->labourRate($header, $customerId),
            'items' => $items->map(fn ($i) => [
                'id'             => $i->id,
                'tariff_code'    => $i->tariff_code,
                'description'    => $i->description,
                'operation_type' => $i->operation_type,
                'unit_type'      => $i->unit_type,
                'flat'           => $i->flat_price !== null,
                'prices'         => ($i->is_default_price ? 'Default: ' : '') . $i->priceLabel(),
            ])->values(),
        ]);
    }

    // ── AJAX: price one item ──────────────────────────────────────────────────

    /** `qty`: the count for pieces, otherwise the size of one; `repeats`: how many of that size. */
    public function rateLookup(Request $request, MrTariffMatcher $matcher, TariffRateCalculator $calculator)
    {
        $request->validate([
            'item_id'     => 'required|exists:mr_tariff_items,id',
            'qty'         => 'required|numeric|min:0.01|max:99999',
            'repeats'     => 'nullable|integer|min:1|max:999',
            'customer_id' => 'nullable|exists:customers,id',
            'labor_rate'  => 'nullable|numeric|min:0',
        ]);

        $item = MrTariffItem::with('slabs', 'tariffHeader')->findOrFail($request->item_id);
        $qty  = (float) $request->qty;
        $pieces = MeasureUnit::convert(1, $item->unit_type, MeasureUnit::PIECES) !== null;
        if ($pieces && fmod($qty, 1.0) !== 0.0) {
            return response()->json(['message' => 'Pieces are counted in whole numbers.'], 422);
        }

        // A rate typed on the screen wins over the tariff's.
        $rate = (float) $request->labor_rate > 0
            ? (float) $request->labor_rate
            : $matcher->labourRate($item->tariffHeader, $request->integer('customer_id') ?: null);

        return response()->json($calculator->calculate(
            $item, $pieces ? (int) $qty : (int) ($request->repeats ?: 1), $pieces ? null : $qty, $rate
        ));
    }
}
