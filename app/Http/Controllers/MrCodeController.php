<?php

namespace App\Http\Controllers;

use App\Models\MrCode;
use App\Models\MrCodeFamily;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MrCodeController extends Controller
{
    public function __construct()
    {
        $this->middleware('can:masters.mr-codes.view')->only(['index']);
        $this->middleware('can:masters.mr-codes.create')->only(['store']);
        $this->middleware('can:masters.mr-codes.edit')->only(['update', 'toggleActive', 'reorder']);
        $this->middleware('can:masters.mr-codes.delete')->only(['destroy']);
    }

    /** Resolve and validate the code type from the route segment. */
    private function resolveType(string $type): string
    {
        abort_unless(in_array($type, MrCode::validTypes(), true), 404);
        return $type;
    }

    public function index(Request $request, string $mrCodeType)
    {
        $type = $this->resolveType($mrCodeType);

        // Filters: IICL or the yard's own, equipment family, active, text.
        $filters = [
            'standard' => in_array($request->query('standard'), ['iicl', 'own'], true) ? $request->query('standard') : null,
            'family'   => array_key_exists($request->query('family'), MrCodeFamily::FAMILIES) ? $request->query('family') : null,
            'status'   => in_array($request->query('status'), ['active', 'inactive'], true) ? $request->query('status') : null,
            'q'        => trim((string) $request->query('q')),
        ];

        $items = MrCode::ofType($type)
            ->with('families')
            ->when($filters['standard'], fn ($q, $s) => $q->where('is_iicl', $s === 'iicl'))
            ->when($filters['family'], fn ($q, $f) => $q->whereHas('families', fn ($fq) => $fq->where('family', $f)))
            ->when($filters['status'], fn ($q, $s) => $q->where('is_active', $s === 'active'))
            ->when($filters['q'] !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('code', 'like', $filters['q'] . '%')
                ->orWhere('name', 'like', '%' . $filters['q'] . '%')))
            ->orderBy('sort_order')->orderBy('code')
            ->get();

        return view('masters.mr-codes.index', [
            'type'      => $type,
            'typeLabel' => MrCode::TYPES[$type],
            'items'     => $items,
            'filters'   => $filters,
            'filtered'  => (bool) array_filter($filters, fn ($v) => $v !== null && $v !== ''),
            'totals'    => MrCode::ofType($type)->selectRaw('COUNT(*) total, SUM(is_active) active, SUM(is_iicl) iicl')->first(),
        ]);
    }

    public function store(Request $request, string $mrCodeType)
    {
        $type = $this->resolveType($mrCodeType);

        $data = $request->validate([
            'code'        => ['required', 'string', 'max:10', Rule::unique('mr_codes')->where('type', $type)],
            'name'        => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $data['type']       = $type;
        $data['code']       = strtoupper(trim($data['code']));
        $data['sort_order'] = MrCode::ofType($type)->max('sort_order') + 1;

        MrCode::create($data);

        return back()->with('success', "{$data['code']} - {$data['name']} added.");
    }

    public function update(Request $request, string $mrCodeType, MrCode $mrCode)
    {
        $type = $this->resolveType($mrCodeType);
        abort_unless($mrCode->type === $type, 404);

        $data = $request->validate([
            'code'        => ['required', 'string', 'max:10',
                              Rule::unique('mr_codes')->where('type', $type)->ignore($mrCode->id)],
            'name'        => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $data['code'] = strtoupper(trim($data['code']));

        // An IICL code is matched by its code on every import; changing it
        // would orphan this row and the import would create the code again.
        if ($mrCode->is_iicl && $data['code'] !== $mrCode->code) {
            return back()->with('error', "{$mrCode->code} is an IICL code: its name and description can be edited, not the code.");
        }

        $mrCode->update($data);

        return back()->with('success', "{$mrCode->code} - {$mrCode->name} updated.");
    }

    public function toggleActive(string $mrCodeType, MrCode $mrCode)
    {
        $type = $this->resolveType($mrCodeType);
        abort_unless($mrCode->type === $type, 404);

        $mrCode->update(['is_active' => !$mrCode->is_active]);
        $state = $mrCode->is_active ? 'activated' : 'deactivated';

        return back()->with('success', "\"{$mrCode->code}\" {$state}.");
    }

    public function destroy(string $mrCodeType, MrCode $mrCode)
    {
        $type = $this->resolveType($mrCodeType);
        abort_unless($mrCode->type === $type, 404);

        // The next import would bring it straight back; switching it off is
        // what removes it from the pickers.
        if ($mrCode->is_iicl) {
            return back()->with('error', "{$mrCode->code} is an IICL code and cannot be deleted. Deactivate it instead.");
        }

        $mrCode->delete();

        return back()->with('success', "{$mrCode->code} - {$mrCode->name} deleted.");
    }

    public function reorder(Request $request, string $mrCodeType)
    {
        $this->resolveType($mrCodeType);

        $request->validate([
            'order'   => ['required', 'array'],
            'order.*' => ['integer', 'exists:mr_codes,id'],
        ]);

        foreach ($request->order as $position => $id) {
            MrCode::where('id', $id)->update(['sort_order' => $position + 1]);
        }

        return response()->json(['ok' => true]);
    }
}
