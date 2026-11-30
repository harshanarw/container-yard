<?php

namespace Database\Seeders;

use App\Models\ChargeCode;
use App\Models\WashingTariff;
use Illuminate\Database\Seeder;

/**
 * Default (non-customer) washing rates in USD, for the yard to change under
 * Setup -> Tariffs -> Washing.
 *
 * Adds what is missing and NEVER changes an existing rate, on or off: yards
 * set their own (it used to put its sample rates back over them).
 *
 *   standard   5 / 10 / 10. 5.00 is the usual WW rate in the yard's tariff
 *              workbook, which gives no box sizes
 *   steam      20.00, the higher of the workbook's two SW rates
 *   chemical   25.00, a starting figure: the workbook's CC column is empty
 */
class WashingTariffSeeder extends Seeder
{
    private const RATES = [
        'standard' => ['20' => 5.00, '40' => 10.00, '45' => 10.00],
        'steam'    => ['20' => 20.00, '40' => 20.00, '45' => 20.00],
        'chemical' => ['20' => 25.00, '40' => 25.00, '45' => 25.00],
    ];

    public function run(): void
    {
        // Internal cleaning -> WSH (Washing / Interior); external -> PSWSH (Pressure Wash).
        $charge = [
            'internal' => ChargeCode::where('code', 'WSH')->first(),
            'external' => ChargeCode::where('code', 'PSWSH')->first(),
        ];
        $from = now()->startOfYear()->toDateString();

        foreach ($charge as $scope => $code) {
            foreach (self::RATES as $type => $sizes) {
                $general = fn () => WashingTariff::whereNull('customer_id')->where('wash_scope', $scope)->where('wash_type', $type);
                if ($general()->whereNull('container_size')->exists()) {
                    continue;   // one rate for every size: a rate by size would override it
                }
                foreach ($sizes as $size => $rate) {
                    if ($general()->where('container_size', (string) $size)->exists()) {
                        continue;
                    }
                    WashingTariff::create([
                        'customer_id'    => null,
                        'wash_scope'     => $scope,
                        'wash_type'      => $type,
                        'container_size' => (string) $size,
                        'rate'           => $rate,
                        'currency'       => 'USD',
                        'charge_code_id' => $code?->id,
                        'tax_code_id'    => $code?->tax_code_id,
                        'is_active'      => true,
                        'valid_from'     => $from,
                        'notes'          => 'Default rate, not yet confirmed by the yard',
                    ]);
                }
            }
        }
    }
}
