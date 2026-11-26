<?php

namespace App\Http\Controllers;

use App\Services\HireTermsService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The live price preview under the Hire Terms fields, on both the lease and
 * the rental forms. It prices through the same code billing uses, so what the
 * form shows is what the invoice will say.
 */
class HireTermsController extends Controller
{
    public function preview(Request $request, HireTermsService $terms)
    {
        abort_unless(
            $request->user()?->can('yard.lessor-hire.create') || $request->user()?->can('yard.hire.create'),
            403,
        );

        $days = max(1, min(3650, $request->integer('days', 30)));

        try {
            return response()->json(['ok' => true] + $terms->preview(
                $request->only(['hire_currency', 'partial_tier_rule', 'tiers']),
                $days,
            ));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'errors' => array_values(collect($e->errors())->flatten()->all())]);
        }
    }
}
