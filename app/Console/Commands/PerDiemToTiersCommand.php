<?php

namespace App\Console\Commands;

use App\Models\LessorOnHire;
use App\Services\Billing\HireTierPricing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Turn the old single per-diem rate on leases into hire terms (Rule 6.5).
 *
 * Before hire terms had a screen, a lease could carry only `per_diem_rate`:
 * one number, no currency, used for the P&L estimate and never for billing.
 * Container Hire Charges prices from rate tiers, so those leases could not be
 * billed at all. This gives each one a single open-ended daily tier at its
 * per-diem rate, in the base currency, which is what the per-diem meant.
 *
 * Leases that already have terms are left alone. `per_diem_rate` itself is
 * kept as history.
 *
 * **Reports by default.** `--fix` writes the tiers.
 *
 *   php artisan leases:per-diem-to-tiers
 *   php artisan leases:per-diem-to-tiers --fix
 */
class PerDiemToTiersCommand extends Command
{
    protected $signature = 'leases:per-diem-to-tiers {--fix : create the daily tier for each lease listed; default is a report}';

    protected $description = 'Give leases that only have a per-diem rate a matching daily hire-terms tier (report only unless --fix).';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');

        $leases = LessorOnHire::with(['container', 'lessor', 'yardJob'])
            ->where('per_diem_rate', '>', 0)
            ->whereDoesntHave('rateTiers')
            ->orderBy('id')
            ->get();

        if ($leases->isEmpty()) {
            $this->info('Every lease with a per-diem rate already has hire terms. Nothing to do.');

            return self::SUCCESS;
        }

        $this->table(
            ['Lease', 'Job', 'Container', 'Lessor', 'Status', 'Per-diem', 'Becomes'],
            $leases->map(fn (LessorOnHire $l) => [
                $l->id,
                $l->yardJob?->job_no,
                $l->container?->container_no,
                $l->lessor?->name,
                $l->status,
                number_format((float) $l->per_diem_rate, 2),
                'Daily @ ' . number_format((float) $l->per_diem_rate, 2) . ' (' . $l->hireCurrency() . ', open-ended)',
            ])->all(),
        );

        if (! $fix) {
            $this->line('');
            $this->line("{$leases->count()} lease(s). Report only. Run again with --fix to create the tiers.");

            return self::SUCCESS;
        }

        DB::transaction(function () use ($leases) {
            foreach ($leases as $lease) {
                $lease->rateTiers()->create([
                    'sequence'  => 1,
                    'unit'      => HireTierPricing::UNIT_DAILY,
                    'rate'      => round((float) $lease->per_diem_rate, 2),
                    'max_units' => null,
                ]);
            }
        });

        $this->info("Created a daily tier on {$leases->count()} lease(s).");

        return self::SUCCESS;
    }
}
