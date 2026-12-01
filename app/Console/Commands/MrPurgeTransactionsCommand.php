<?php

namespace App\Console\Commands;

use App\Facades\Documents;
use App\Models\Document;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delete every M&R transaction: surveys (damages, checklists,
 * photos), estimates (lines, approval actions, portal links), work orders and
 * draft repair invoices, with their documents and photo files. Master data
 * (codes, tariffs, rules), containers, gate movements and jobs are kept.
 *
 * Made for the switch to IICL codes (docs/mr-cedex-plan.md), when the yard
 * decided the M&R records on live were test data. Narrower than
 * cyms:reset-transactions, which wipes every module.
 *
 * Reports by default; `--fix` deletes. **Refuses** while any repair invoice is
 * past draft or has a ledger posting: that is money, not test data.
 *
 * After it, re-derive the containers' M&R status, report first:
 *   php artisan containers:reconcile-mr-status          (then --fix)
 */
class MrPurgeTransactionsCommand extends Command
{
    protected $signature = 'mr:purge-transactions {--fix : delete (otherwise report only)}';

    protected $description = 'Delete all surveys, estimates, work orders and draft repair invoices (report; --fix to delete)';

    /** The records whose documents, approvals and portal links go with them. */
    private const OWNERS = [
        'App\\Models\\Survey', 'App\\Models\\Estimate', 'App\\Models\\WorkOrder', 'App\\Models\\RepairInvoice',
    ];

    /** In deletion order: children before parents. */
    private const TABLES = [
        'repair_invoice_lines', 'repair_invoices',
        'work_order_lines', 'work_orders',
        'estimate_approval_actions', 'estimate_authorisations', 'estimate_versions', 'estimate_line_items', 'estimates',
        'damages', 'survey_checklists', 'survey_photos', 'surveys',
    ];

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');

        $this->info(($fix ? 'Deleting' : 'Report only (add --fix to delete)') . ' - database: '
            . config('database.connections.' . config('database.default') . '.database'));

        // ── Refuse over anything financial ─────────────────────────────────
        $billed = DB::table('repair_invoices')->where('status', '!=', 'draft')->count();
        $posted = Schema::hasTable('invoice_postings')
            ? DB::table('invoice_postings')->whereIn('invoice_type', ['repair', 'App\\Models\\RepairInvoice'])->count()
            : 0;
        if ($billed || $posted) {
            $this->error("Refused: {$billed} repair invoice(s) past draft and {$posted} ledger posting(s) for repair invoices. "
                . 'Those are financial records; reverse them through Finance first.');
            return self::FAILURE;
        }

        // ── What would go ──────────────────────────────────────────────────
        $counts = [];
        foreach (self::TABLES as $t) {
            $counts[$t] = DB::table($t)->count();
        }
        $documents  = Document::whereIn('documentable_type', self::OWNERS)->get();
        $approvals  = DB::table('approval_requests')->whereIn('approvable_type', self::OWNERS)->count();
        $portal     = DB::table('portal_tokens')->whereIn('tokenable_type', self::OWNERS)->count();
        // gate_movements.survey_id was dropped in 000327 (the link is surveys.gate_movement_id).
        $hasMovementLink = Schema::hasColumn('gate_movements', 'survey_id');
        $linkedGate = $hasMovementLink ? DB::table('gate_movements')->whereNotNull('survey_id')->count() : 0;
        $photoFiles = DB::table('survey_photos')->whereNotNull('photo_path')->pluck('photo_path');

        $rows = collect($counts)->map(fn ($n, $t) => [$t, $n])->values()->all();
        $rows[] = ['documents (surveys, estimates, ...)', $documents->count()];
        $rows[] = ['approval_requests', $approvals];
        $rows[] = ['portal_tokens (estimate links)', $portal];
        $rows[] = ['gate_movements.survey_id (cleared, rows kept)', $linkedGate];
        $this->table(['Table', 'Rows'], $rows);
        $this->line('Files: ' . $documents->count() . ' document(s), ' . $photoFiles->count() . ' survey photo(s).');
        $this->line('Kept: M&R codes, tariffs and rules, containers, gate movements, jobs, numbering.');

        if (! $fix) {
            $this->line('');
            $this->line('Take a database and files backup, then run with --fix.');
            return self::SUCCESS;
        }

        // ── Delete ─────────────────────────────────────────────────────────
        DB::transaction(function () {
            DB::table('approval_requests')->whereIn('approvable_type', self::OWNERS)->delete(); // actions cascade
            DB::table('portal_tokens')->whereIn('tokenable_type', self::OWNERS)->delete();
            if (Schema::hasColumn('gate_movements', 'survey_id')) {
                DB::table('gate_movements')->whereNotNull('survey_id')->update(['survey_id' => null]);
            }
            DB::table('estimates')->whereNotNull('parent_estimate_id')->update(['parent_estimate_id' => null]);
            foreach (self::TABLES as $t) {
                DB::table($t)->delete();
            }
        });

        // Files last, once the rows are gone: a failure here leaves a file,
        // never a record pointing at nothing. Documents::delete removes the
        // file from whichever storage provider holds it, then its row.
        $docFailures = 0;
        foreach ($documents as $doc) {
            try {
                Documents::delete($doc);
            } catch (\Throwable) {
                $docFailures++;
            }
        }
        $photos = 0;
        foreach ($photoFiles as $path) {
            $full = public_path(ltrim($path, '/'));
            if (is_file($full) && @unlink($full)) {
                $photos++;
            }
        }

        $this->info('Done. ' . array_sum($counts) . ' rows deleted; ' . ($documents->count() - $docFailures)
            . " document(s) and {$photos} photo file(s) removed.");
        if ($docFailures) {
            $this->warn("{$docFailures} document(s) could not be deleted from storage; re-run to retry.");
        }
        $this->warn('Next: php artisan containers:reconcile-mr-status   (report, then --fix)');

        return self::SUCCESS;
    }
}
