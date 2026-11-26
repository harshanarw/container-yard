<?php

namespace App\Services;

use App\Models\Container;
use App\Models\ContainerHire;
use App\Models\LessorOnHire;
use App\Models\YardJob;
use App\Models\YardJobType;
use App\Models\YardStorage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ContainerHireService
{
    /**
     * Begin an on-hire period for a container already in the yard.
     *
     * Creates:
     *   1. Closes the original customer's open YardStorage on (on_hire_date - 1)
     *   2. Opens a new YardStorage for the hire customer (or internal) from on_hire_date
     *   3. Creates the ContainerHire record linking both
     *
     * @param  array{
     *   on_hire_date: string,
     *   hire_customer_id: int|null,
     *   hire_reference: string|null,
     *   on_hire_notes: string|null,
     * } $data
     */
    public function onHire(Container $container, array $data, int $userId): ContainerHire
    {
        $onHireDate = Carbon::parse($data['on_hire_date']);

        $this->guardOnHire($container, $onHireDate);

        return DB::transaction(function () use ($container, $data, $onHireDate, $userId) {
            $lease = LessorOnHire::where('container_id', $container->id)
                ->where('status', 'active')->first();

            // The open YardStorage belonging to the original customer.
            //
            // **Absent under a lease, and that is correct.** A lease-in already
            // suspended the line's storage and left a zero-rated `lease_in` row
            // in its place, so there is no billable stay for this letting to
            // split — and none should be created. Storage stays suspended for
            // the whole lease whether the box is out with a renter or sitting
            // on the ground, because the line is not billed either way.
            //
            // Without a lease there must be one: a letting that cannot find the
            // stay it is interrupting would leave the original customer being
            // billed storage while somebody else has the container.
            $originalStorage = YardStorage::where('container_id', $container->id)
                ->whereNull('gate_out_date')
                ->whereIn('hire_type', ['normal', 'resumed'])
                ->latest('gate_in_date')
                ->first();

            if (! $originalStorage && ! $lease) {
                throw new \RuntimeException(
                    "Container {$container->container_no} has no open storage record to suspend, "
                    . 'and is not on hire from a lessor. Check its gate-in before letting it out.'
                );
            }

            $originalCustomerId = $originalStorage?->customer_id
                ?? $lease?->yardJob?->customer_id;
            $originalGateIn     = $originalStorage?->billing_gate_in_date
                ?? $lease?->original_gate_in_date;

            // 1. Close the original customer's storage the day before hire starts.
            //    For a same-day hire this is gate_in − 1 — a zero-length (empty)
            //    chargeable window, which storage billing skips, so the original
            //    customer accrues no storage. Keeping the split (rather than
            //    repurposing) preserves the original record intact so cancel and
            //    off-hire behave identically to a normal hire.
            $originalStorage?->update([
                'gate_out_date' => $onHireDate->copy()->subDay()->toDateString(),
                'updated_at'    => now(),
            ]);

            // 2. Open a hire-period storage record, unless a lease already
            //    suspended storage — a second zero-rated row would say nothing
            //    the first does not.
            //    customer_id is null for internal hires — this prevents the original
            //    customer from being billed for the hire period via WHERE customer_id = ?
            $hireStorage = $originalStorage === null ? null : YardStorage::create([
                'container_id'  => $container->id,
                'customer_id'   => $data['hire_customer_id'] ?? null,
                'gate_in_date'  => $onHireDate->toDateString(),
                'gate_out_date' => null,
                'free_days'     => 0,
                'daily_rate'    => 0,
                'hire_type'     => 'on_hire',
            ]);

            // 3. The re-let's own job, under whatever it happens inside.
            //
            //    A lease first, if there is one: the yard took the box on hire
            //    and is now putting it out, so the lease's margin is its own
            //    cost netted against this job's revenue. Failing that, the
            //    stay's job, so the re-let still sits inside the visit rather
            //    than floating beside it.
            $lease   = LessorOnHire::where('container_id', $container->id)
                ->where('status', 'active')->first();
            // The stay's main job, never an earlier rental the latest gate-in
            // (a hire return) happens to carry; inspect() shows the same one.
            $stayJob = $lease?->yardJob
                ?? app(ContainerCustodyService::class)->visitJob($container)?->rootJob();

            $job = $this->openReletJob($container, $stayJob, $data, $onHireDate, $userId);

            // 4. Create the ContainerHire record
            $hire = ContainerHire::create([
                'yard_job_id'              => $job?->id,
                'lessor_on_hire_id'        => $lease?->id,
                'container_id'             => $container->id,
                'original_customer_id'     => $originalCustomerId,
                'hire_customer_id'         => $data['hire_customer_id'] ?? null,
                'on_hire_date'             => $onHireDate->toDateString(),
                'original_gate_in_date'    => $originalGateIn->toDateString(),
                'off_hire_date'            => null,
                'hire_reference'           => $data['hire_reference'] ?? null,
                'on_hire_notes'            => $data['on_hire_notes'] ?? null,
                'status'                   => 'active',
                'original_yard_storage_id' => $originalStorage?->id,
                'hire_yard_storage_id'     => $hireStorage?->id,
                'created_by'               => $userId,
                'updated_by'               => $userId,
            ]);

            // Back-fill hire_id on both storage records, where they exist.
            $originalStorage?->update(['hire_id' => $hire->id]);
            $hireStorage?->update(['hire_id' => $hire->id]);

            return $hire->fresh([
                'container', 'originalCustomer', 'hireCustomer',
                'originalYardStorage', 'hireYardStorage',
            ]);
        });
    }

    /**
     * The job a re-let runs under.
     *
     * Its counterparty is the renting customer and the yard bills them, so the
     * direction stays receivable — the opposite of the lease above it, which is
     * the whole point of keeping them as separate jobs. `held_by` is the renter
     * too: they physically take the box away, and the gate needs to name them
     * at both ends without guessing from a job type code.
     *
     * Null for an internal re-let with no counterparty at all — the yard using
     * its own leased box for storage. `yard_jobs.customer_id` is not nullable,
     * and inventing a party to satisfy the column would put a fictional name on
     * a P&L.
     */
    private function openReletJob(
        Container $container,
        ?YardJob $parent,
        array $data,
        Carbon $onHireDate,
        int $userId,
    ): ?YardJob {
        $hirer = $data['hire_customer_id'] ?? null;

        if (! $hirer) {
            return null;
        }

        $type = YardJobType::where('job_type_code', 'CONTAINER_RELET')->first();

        if (! $type) {
            // The job type is seeded, not migrated. A yard that has not run the
            // seeder should still be able to re-let a container; it simply does
            // so without a costed job, exactly as it did before this change.
            return null;
        }

        ['job_no' => $jobNo, 'job_seq' => $jobSeq] = YardJob::generateJobNo($type, $parent);

        return YardJob::create([
            'parent_job_id'       => $parent?->id,
            'job_no'              => $jobNo,
            'job_seq'             => $jobSeq,
            'job_type_id'         => $type->id,
            'job_type_code'       => $type->job_type_code,
            'type_short_code'     => $type->type_short_code,
            'customer_id'         => $hirer,
            'billing_direction'   => YardJob::DIRECTION_RECEIVABLE,
            'held_by_customer_id' => $hirer,
            'status'              => 'open',
            'started_at'          => $onHireDate,
            'created_by'          => $userId,
        ]);
    }

    /**
     * Complete an off-hire: close the hire storage and resume original customer billing.
     *
     * Creates:
     *   1. Closes the hire YardStorage on (off_hire_date - 1)
     *   2. Opens a new YardStorage for the original customer from off_hire_date,
     *      carrying the original physical gate-in date for free-day continuity
     *   3. Updates the ContainerHire record to completed
     *
     * @param  array{
     *   off_hire_date: string,
     *   off_hire_notes: string|null,
     * } $data
     */
    public function offHire(ContainerHire $hire, array $data, int $userId): ContainerHire
    {
        if (! $hire->isActive()) {
            throw new \RuntimeException('Only active hires can be off-hired.');
        }

        $offHireDate = Carbon::parse($data['off_hire_date']);

        if ($offHireDate->lte($hire->on_hire_date)) {
            throw new \RuntimeException(
                'Off-hire date must be at least one day after the on-hire date. '
                . 'The hire period must span at least one day.'
            );
        }

        return DB::transaction(function () use ($hire, $data, $offHireDate, $userId) {
            // Reload hire with locks to prevent race conditions
            $hire = ContainerHire::lockForUpdate()->findOrFail($hire->id);

            if (! $hire->isActive()) {
                throw new \RuntimeException('Only active hires can be off-hired.');
            }

            // Load the open hire storage. Absent on a letting made under a
            // lease: the lease had already suspended storage, so the letting
            // opened none of its own and there is none to close or resume.
            $hireStorage = $hire->hire_yard_storage_id
                ? YardStorage::where('id', $hire->hire_yard_storage_id)->lockForUpdate()->firstOrFail()
                : null;

            if (! $hireStorage) {
                // Nothing to unwind on the storage side. The box is back with
                // the yard, which still holds it on hire from the line, so
                // storage stays suspended until the lease itself ends.
                if ($hire->yardJob) {
                    app(JobLifecycleService::class)->complete($hire->yardJob, $userId, 'Rental closed (off-hire ' . $offHireDate->format('d M Y') . ')');
                }

                $hire->update([
                    'off_hire_date'  => $offHireDate->toDateString(),
                    'off_hire_notes' => $data['off_hire_notes'] ?? null,
                    'status'         => 'completed',
                    'updated_by'     => $userId,
                ]);

                return $hire->fresh(['container', 'originalCustomer', 'hireCustomer', 'yardJob']);
            }

            // Determine the original physical gate-in date (for free-day continuity).
            // Primary: denormalised date on hire record (survives original storage deletion).
            // Fallback: live originalYardStorage billing date, then hire storage gate_in.
            $originalStorage    = $hire->originalYardStorage;
            $originalGateInDate = $hire->original_gate_in_date
                ?? $originalStorage?->billing_gate_in_date
                ?? $hireStorage->gate_in_date;

            // 1. Close the hire storage the day before off-hire
            $hireStorage->update([
                'gate_out_date' => $offHireDate->copy()->subDay()->toDateString(),
            ]);

            // 2. Open a resumed storage for the original customer
            $resumedStorage = YardStorage::create([
                'container_id'           => $hire->container_id,
                'customer_id'            => $hire->original_customer_id,
                'gate_in_date'           => $offHireDate->toDateString(),
                'gate_out_date'          => null,
                'free_days'              => $originalStorage?->free_days ?? 0,
                'daily_rate'             => $originalStorage?->daily_rate ?? 0,
                'hire_type'              => 'resumed',
                'hire_id'                => $hire->id,
                'effective_gate_in_date' => $originalGateInDate->toDateString(),
            ]);

            // 3. Close the re-let's job: this letting is over. The lease above
            //    it stays open -- the box can be re-let again tomorrow, and
            //    that will be a new sub-job under the same lease.
            if ($hire->yardJob) {
                app(JobLifecycleService::class)->complete($hire->yardJob, $userId, 'Rental closed (off-hire ' . $offHireDate->format('d M Y') . ')');
            }

            // 4. Mark hire as completed
            $hire->update([
                'off_hire_date'           => $offHireDate->toDateString(),
                'off_hire_notes'          => $data['off_hire_notes'] ?? null,
                'status'                  => 'completed',
                'resumed_yard_storage_id' => $resumedStorage->id,
                'updated_by'              => $userId,
            ]);

            return $hire->fresh([
                'container', 'originalCustomer', 'hireCustomer',
                'originalYardStorage', 'hireYardStorage', 'resumedYardStorage',
            ]);
        });
    }

    /**
     * Cancel an active hire: reopen the original customer's storage as if hire never happened.
     * Blocked if the hire storage already has invoices against it.
     */
    public function cancelHire(ContainerHire $hire, int $userId): ContainerHire
    {
        if (! $hire->isActive()) {
            throw new \RuntimeException('Only active hires can be cancelled.');
        }

        return DB::transaction(function () use ($hire, $userId) {
            $hire = ContainerHire::lockForUpdate()->findOrFail($hire->id);

            if (! $hire->isActive()) {
                throw new \RuntimeException('Only active hires can be cancelled.');
            }

            // Lock hireStorage explicitly to prevent concurrent cancel/off-hire races
            $hireStorage = $hire->hire_yard_storage_id
                ? YardStorage::lockForUpdate()->find($hire->hire_yard_storage_id)
                : null;

            // Guard: block cancel if hire period has been invoiced
            if ($hireStorage && $this->storageHasInvoices($hireStorage)) {
                throw new \RuntimeException(
                    'Cannot cancel: the hire period has already been invoiced. '
                    . 'Complete off-hire instead.'
                );
            }

            // Reopen the original storage (remove the administrative gate-out).
            // Use findOrFail via ID to avoid silent null from stale lazy-load.
            if ($hire->original_yard_storage_id) {
                YardStorage::findOrFail($hire->original_yard_storage_id)->update([
                    'gate_out_date' => null,
                    'hire_id'       => null,
                ]);
            }

            // Delete the hire storage record
            $hireStorage?->delete();

            $hire->update([
                'status'               => 'cancelled',
                'hire_yard_storage_id' => null,
                'updated_by'           => $userId,
            ]);

            // The rental's job goes with it. Left open, it would hold the stay's
            // main job "awaiting sub jobs" for a rental that never happened.
            if ($hire->yardJob && $hire->yardJob->isActive()) {
                app(JobLifecycleService::class)->cancel($hire->yardJob, $userId, 'Rental cancelled');
            }

            return $hire->fresh(['container', 'originalCustomer', 'hireCustomer']);
        });
    }

    // ── What may be rented out (Rule 6.4) ─────────────────────────────────────

    /** Statuses a box can be rented out from: on the ground, not in repair. */
    public const RENTABLE_STATUSES = ['in_yard', 'available'];

    /**
     * The party ids that mean "the yard owns this box": the Company Settings
     * internal customer, and the managed `SELF` placeholder if one exists.
     * Read without creating anything. Until Phase 7 gives the master an
     * ownership field (G6.1), the master's owner is the only mark of it.
     *
     * @return int[]
     */
    public static function yardOwnerIds(): array
    {
        return array_values(array_unique(array_filter([
            InternalPartyService::configuredId(),
            \App\Models\Customer::where('code', InternalPartyService::CODE)->value('id'),
        ])));
    }

    /**
     * Everything the Rent Out screen shows when a container is picked, and
     * the checks the save repeats.
     *
     * Only a box the yard may let can be rented out: one it holds under an
     * active On-Hire In, or one it owns (the master's owner is the yard's own
     * party). A shipping line's box on an ordinary stay is not the yard's to
     * let. Blockers stop the rental; warnings are shown and the clerk may go on.
     */
    public function inspect(Container $container): array
    {
        $container->loadMissing('customer');

        $lease = LessorOnHire::with(['yardJob.customer', 'lessor'])
            ->where('container_id', $container->id)->where('status', 'active')->first();
        $yardOwned = in_array((int) $container->customer_id, static::yardOwnerIds(), true);

        $custody    = app(ContainerCustodyService::class);
        $visitState = \App\Support\ContainerVisitState::for($container);
        $lifecycle  = app(JobLifecycleService::class);

        // The job the rental hangs under: the lease's, else the stay's main job.
        $parent = $lease?->yardJob ?? $custody->visitJob($container)?->rootJob();
        $parent?->loadMissing(['jobType', 'customer']);

        $storage = YardStorage::where('container_id', $container->id)
            ->whereNull('gate_out_date')
            ->whereIn('hire_type', ['normal', 'resumed'])
            ->orderBy('gate_in_date')
            ->first();

        $blockers = [];
        $warnings = [];

        if (! in_array($container->status, self::RENTABLE_STATUSES, true)) {
            $blockers[] = "Container {$container->container_no} is not available in the yard (status: {$container->status}).";
        }
        if ($rental = ContainerHire::with('yardJob')->where('container_id', $container->id)->where('status', 'active')->first()) {
            $blockers[] = 'It is already rented out (' . ($rental->yardJob?->job_no ?? 'rental #' . $rental->id) . '). Off-hire it first.';
        }
        if (! $lease && ! $yardOwned) {
            $blockers[] = 'It belongs to ' . ($container->customer?->name ?? 'another party')
                . ' and is not on hire to the yard. Only yard-owned boxes and boxes taken in on an On-Hire In can be rented out.';
        }
        if ($visitState->isLaden()) {
            $blockers[] = 'The box is laden on this visit. A rental goes out empty: the cargo must be unloaded or transferred first.';
        }
        if ($yardOwned && ! $lease && ! $storage) {
            $blockers[] = 'This yard-owned box has no open stay. Record its gate-in first.';
        }
        if ($parent && ! in_array($parent->status, [YardJob::STATUS_OPEN, YardJob::STATUS_IN_PROGRESS], true)) {
            $blockers[] = "Its job {$parent->job_no} is " . strtolower(YardJob::statusLabel($parent->status))
                . '. A rental can only start inside an open job.';
        }
        if ($parent && ($open = $lifecycle->openDescendants($parent))->isNotEmpty()) {
            $blockers[] = "Job {$parent->job_no} has sub jobs still open: " . $lifecycle->describe($open) . '. Close them first.';
        }

        // Hire states ("On hire") say who holds the box, not its condition.
        $hireStates = [\App\Support\MrStatusCatalogue::ON_HIRE, \App\Support\MrStatusCatalogue::LEASED_IN];
        if ($container->mr_status && ! in_array($container->mr_status, $hireStates, true)
            && ! ($container->export_ready && ! $container->mrStatusHasExpired())) {
            $warnings[] = 'M&R: ' . \App\Support\MrStatusCatalogue::label($container->mr_status, $container->mr_lane)
                . '. The box is not marked export ready; check its condition before letting it go.';
        }
        if (! $parent && ($lease || $yardOwned)) {
            $warnings[] = 'No job found for this box. The rental will be a job of its own, not a sub job.';
        }

        // Earliest on-hire day. Under a lease: the lease's start, and not inside
        // an earlier rental of it. Yard-owned: the stay's start, after any
        // storage already invoiced.
        $invoicedThrough = null;
        if ($lease) {
            $lastOff = ContainerHire::where('lessor_on_hire_id', $lease->id)
                ->where('status', 'completed')->max('off_hire_date');
            $earliest = collect([$lease->on_hire_date, $lastOff ? Carbon::parse($lastOff) : null])
                ->filter()->max();
        } else {
            $arrival = $custody->latestGateIn($container);
            $invoicedThrough = $arrival ? app(LessorOnHireService::class)->storageInvoicedThrough($container, $arrival) : null;
            $earliest = collect([$storage?->gate_in_date, $invoicedThrough?->copy()->addDay()])->filter()->max();
        }

        $type = YardJobType::where('job_type_code', 'CONTAINER_RELET')->first();

        return [
            'container' => [
                'id'           => $container->id,
                'container_no' => $container->container_no,
                'size_type'    => trim($container->size . "' " . $container->type_code),
                'condition'    => $container->condition ? ucfirst(str_replace('_', ' ', $container->condition)) : null,
                'cargo_status' => ucfirst($visitState->cargoStatus),
                'mr_status'    => $container->mr_status
                    ? \App\Support\MrStatusCatalogue::label($container->mr_status, $container->mr_lane)
                    : null,
                'owner'        => $container->customer?->name,
            ],
            'source' => $lease ? 'lease' : ($yardOwned ? 'yard_owned' : null),
            'lease'  => $lease ? [
                'job_no'       => $lease->yardJob?->job_no,
                'lessor'       => $lease->lessor?->name,
                'on_hire_date' => $lease->on_hire_date?->format('d M Y'),
                'url'          => route('yard.lessor-hires.show', $lease),
            ] : null,
            'parent_job' => $parent ? [
                'job_no' => $parent->job_no,
                'type'   => $parent->jobType?->job_type_name ?? $parent->job_type_code,
                'status' => YardJob::statusLabel($parent->status),
                'badge'  => YardJob::statusBadgeClass($parent->status),
                'url'    => route('yard.jobs.show', $parent),
            ] : null,
            'sub_jobs' => $parent ? $parent->descendants()->load(['jobType', 'customer'])->map(fn (YardJob $j) => [
                'job_no' => $j->job_no,
                'type'   => $j->jobType?->job_type_name ?? $j->job_type_code,
                'party'  => $j->customer?->name,
                'status' => YardJob::statusLabel($j->status),
                'badge'  => YardJob::statusBadgeClass($j->status),
                'url'    => route('yard.jobs.show', $j),
            ])->values()->all() : [],
            'storage' => (! $lease && $storage) ? [
                'since'     => $storage->billing_gate_in_date?->format('d M Y'),
                'customer'  => $storage->customer?->name,
            ] : null,
            'invoiced_through' => $invoicedThrough?->format('d M Y'),
            'earliest_on_hire' => $earliest ? Carbon::parse($earliest)->toDateString() : null,
            'next_job_no'      => $type ? YardJob::generateJobNo($type, $parent)['job_no'] : null,
            'blockers'         => $blockers,
            'warnings'         => $warnings,
        ];
    }

    /**
     * Why this on-hire date cannot be used, or null when it can. A future date
     * is refused by the screen's validation; backdating is allowed.
     */
    public function onHireDateError(array $inspection, Carbon $onHireDate): ?string
    {
        $earliest = $inspection['earliest_on_hire'];

        if ($earliest && $onHireDate->copy()->startOfDay()->lt(Carbon::parse($earliest))) {
            $from = Carbon::parse($earliest)->format('d M Y');

            return match (true) {
                $inspection['source'] === 'lease' => "The on-hire date cannot be before {$from}: the lease starts then, or an earlier rental of it ran until then.",
                (bool) $inspection['invoiced_through'] => "The on-hire date must be after {$inspection['invoiced_through']}, the last day of storage already invoiced.",
                default => "The on-hire date cannot be before the box's gate-in ({$from}).",
            };
        }

        return null;
    }

    // ── Guards ────────────────────────────────────────────────────────────────

    private function guardOnHire(Container $container, Carbon $onHireDate): void
    {
        $inspection = $this->inspect($container);

        if ($inspection['blockers']) {
            throw new \RuntimeException(implode(' ', $inspection['blockers']));
        }

        if ($error = $this->onHireDateError($inspection, $onHireDate)) {
            throw new \RuntimeException($error);
        }
    }

    private function storageHasInvoices(YardStorage $storage): bool
    {
        // Check both invoice types that reference storage records
        return \App\Models\StorageInvoiceDetail::where('container_id', $storage->container_id)
            ->whereBetween('from_date', [
                $storage->gate_in_date->toDateString(),
                $storage->gate_out_date?->toDateString() ?? now()->toDateString(),
            ])
            ->exists();
    }
}
